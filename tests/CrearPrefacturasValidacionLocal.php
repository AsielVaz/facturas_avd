<?php

declare(strict_types=1);

// Crea o verifica prefacturas reales únicamente en la base local. No llama al PAC ni timbra.
$modoCrear = in_array('--crear', $argv, true);
$modoVerificar = in_array('--verificar', $argv, true);
$modoEditar = in_array('--editar', $argv, true);
$modoSincronizar = in_array('--sincronizar-banderas', $argv, true);
if (PHP_SAPI !== 'cli' || (int) $modoCrear + (int) $modoVerificar + (int) $modoEditar + (int) $modoSincronizar !== 1) {
    fwrite(STDERR, "Uso: php tests/CrearPrefacturasValidacionLocal.php --crear|--verificar|--editar|--sincronizar-banderas\n");
    exit(2);
}

require_once dirname(__DIR__) . '/api/FacturaCreacionAdministrador.php';
require_once dirname(__DIR__) . '/api/FacturaPendienteAdministrador.php';

$env = file(dirname(__DIR__) . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$config = [];
foreach ($env as $line) {
    if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
        continue;
    }
    [$key, $value] = array_map('trim', explode('=', $line, 2));
    $config[$key] = trim($value, "\"'");
}
$host = strtolower($config['BD_HOST'] ?? '');
if (!(in_array($host, ['localhost', '::1'], true) || str_starts_with($host, '127.'))
    || ($config['BD_NAME'] ?? '') !== 'salvador') {
    throw new RuntimeException('La conexión no apunta a la base local esperada. Se canceló la creación.');
}

SesionEmpresa::iniciar();
$_SESSION['auth_usuario_id'] = 10054;
$_SESSION['auth_tipo'] = 'administrador_b';
$_SESSION['usuario_id'] = 10054;
$db = Conexion::obtener();
$clienteUsuario = $db->query('SELECT cliente FROM usuarios WHERE id = 10054')->fetchColumn();
if ((int) $clienteUsuario !== 13) {
    throw new RuntimeException('El usuario de prueba ya no corresponde al cliente esperado.');
}
if ($modoSincronizar) {
    $ids = [138443, 138445, 138446, 138449, 138450];
    $consulta = $db->query('SELECT id, retencion_iva_tasa, retencion_transporte, status, uuid, usuario_crea FROM facturas WHERE id IN (138443, 138445, 138446, 138449, 138450) ORDER BY id');
    $filas = $consulta->fetchAll();
    if (count($filas) !== count($ids)) {
        throw new RuntimeException('Falta alguna prefactura local de la batería; no se modificó nada.');
    }
    foreach ($filas as $indice => $fila) {
        if ((int) $fila['id'] !== $ids[$indice] || (int) $fila['usuario_crea'] !== 10054
            || (float) $fila['retencion_iva_tasa'] !== 4.0 || $fila['status'] !== 'Pendiente'
            || trim((string) $fila['uuid']) !== '' || !in_array($fila['retencion_transporte'], ['Si', 'No'], true)) {
            throw new RuntimeException('La prefactura ' . $ids[$indice] . ' cambió; no se modificó nada.');
        }
    }
    $db->beginTransaction();
    try {
        $db->exec("UPDATE facturas SET retencion_transporte = 'Si' WHERE id IN (138443, 138445, 138446, 138449, 138450) AND usuario_crea = 10054 AND status = 'Pendiente' AND retencion_iva_tasa = 4 AND (uuid IS NULL OR TRIM(uuid) = '')");
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    echo "Sincronizadas las cinco prefacturas locales con retención IVA del 4%.\n";
    exit(0);
}

$facturacion = new FacturacionAdministrador($db, 102);
$catalogos = $facturacion->obtenerCatalogos();
$catalogoId = static function (string $grupo, string $clave) use ($catalogos): int {
    foreach ($catalogos[$grupo] as $fila) {
        if ((string) $fila['clave'] === $clave) {
            return (int) $fila['id'];
        }
    }
    throw new RuntimeException("Falta {$grupo}/{$clave} en los catálogos locales.");
};
$item = static fn(int $concepto, int $cantidad, float $precio, string $nombre): array => [
    'concepto_id' => $concepto,
    'cantidad' => $cantidad,
    'precio_unitario' => $precio,
    'descripcion' => '[PRUEBA LOCAL, NO TIMBRAR] ' . $nombre,
    'descuento' => 0,
];
$datos = static function (string $tipo, string $metodo, bool $retenerIva, array $partidas) use ($catalogoId): array {
    return [
        'cliente_id' => 13,
        'perfil_id' => 3696,
        'tipo_factura' => $tipo,
        'fecha' => date('Y-m-d'),
        'moneda_id' => $catalogoId('monedas', 'MXN'),
        'tipo_cambio' => 1,
        'metodo_pago_id' => $catalogoId('metodos_pago', $metodo),
        'forma_pago_id' => $catalogoId('formas_pago', $metodo === 'PPD' ? '99' : '01'),
        'uso_cfdi' => 'G03',
        'exportacion' => '01',
        'iva_modo' => 'concepto',
        'incluir_retencion_isr' => false,
        'incluir_retencion_iva' => $retenerIva,
        'retencion_isr_tasa' => 0,
        // Se envía la tasa anterior a propósito: el servidor debe imponer 4% cuando se marca sí.
        'retencion_iva_tasa' => $retenerIva ? 10.6667 : 0,
        'partidas' => $partidas,
    ];
};

$casos = [
    ['Sencilla neto 16%', 102, $datos('sencilla', 'PUE', false, [$item(4076, 2, 1000, 'Neto 16%')]), 2320.00],
    ['Sencilla total bruto 16%', 102, $datos('sencilla', 'PUE', false, [$item(4076, 1, round(1234.56 / 1.16, 6), 'Total bruto 1234.56')]), 1234.56],
    ['Sencilla mezcla 16%, 0% y no objeto', 102, $datos('sencilla', 'PUE', false, [$item(4076, 2, 2000, 'IVA 16%'), $item(2705, 2, 500, 'IVA 0%'), $item(1937, 1, 300, 'No objeto')]), 5940.00],
    ['Avanzada PUE sin retenciones', 102, $datos('completa', 'PUE', false, [$item(4076, 1, 2000, 'Sin retenciones')]), 2320.00],
    ['Avanzada PUE con IVA retenido 4%', 102, $datos('completa', 'PUE', true, [$item(4076, 1, 2000, 'Retención IVA 4%')]), 2240.00],
    ['Avanzada PPD sin retenciones', 102, $datos('completa', 'PPD', false, [$item(4076, 1, 2000, 'PPD sin retenciones')]), 2320.00],
    ['Avanzada PPD con IVA retenido 4%', 102, $datos('completa', 'PPD', true, [$item(4076, 1, 2000, 'PPD retención IVA 4%')]), 2240.00],
    ['Avanzada mezcla y retención IVA', 102, $datos('completa', 'PUE', true, [$item(4076, 1, 2000, 'IVA 16%'), $item(2705, 1, 500, 'IVA 0%'), $item(1937, 1, 300, 'No objeto')]), 3020.00],
    ['Avanzada objeto 04', 124, $datos('completa', 'PUE', false, [$item(5191, 1, 1000, 'Objeto 02'), $item(2734, 1, 5000, 'Objeto 04')]), 6160.00],
    ['Sencilla redondeo a centavos', 102, $datos('sencilla', 'PUE', false, [$item(4076, 3, 2000.125, 'Precio de tres decimales')]), 6960.44],
    ['Avanzada total bruto y retención 4%', 102, $datos('completa', 'PUE', true, [$item(4076, 1, 1000, 'Total bruto 1160')]), 1120.00],
    ['Avanzada dos conceptos gravados', 102, $datos('completa', 'PUE', true, [$item(4076, 1, 1000, 'Concepto A'), $item(4076, 1, 500, 'Concepto B')]), 1680.00],
];
$idsExistentes = [138439, 138440, 138441, 138442, 138443, 138444, 138445, 138446, 138447, 138448, 138449, 138450];
if ($modoCrear) {
    $consultaExistentes = $db->query('SELECT COUNT(*) FROM facturas WHERE id BETWEEN 138439 AND 138450');
    if ((int) $consultaExistentes->fetchColumn() > 0) {
        throw new RuntimeException('Esta batería ya fue creada. Usa --verificar para evitar duplicados.');
    }
}

// Valida toda la batería antes de escribir una sola prefactura.
foreach ($casos as [$nombre, $empresa, $entrada]) {
    $validacion = (new FacturacionAdministrador($db, $empresa))->validarBorrador($entrada);
    if (!$validacion['valido']) {
        throw new RuntimeException("Prevalidación de {$nombre}: " . implode('; ', $validacion['errores']));
    }
}

$resultados = [];
foreach ($casos as $indice => [$nombre, $empresa, $entrada, $esperado]) {
    try {
        $id = $modoCrear
            ? (int) (new FacturaCreacionAdministrador($db, $empresa))->guardarFactura($entrada)['id']
            : $idsExistentes[$indice];
        $administrador = new FacturaPendienteAdministrador($db, $empresa);
        $pendiente = $administrador->obtener($id);
        $revalidado = $administrador->validar($id, array_replace($pendiente, [
            'incluir_retencion_isr' => false,
            'incluir_retencion_iva' => $entrada['incluir_retencion_iva'],
        ]));
        $xmlRuta = dirname(__DIR__) . '/xml/sinfirma/XML-factura-' . $id . '.xml';
        $xml = new DOMDocument();
        if (!$xml->load($xmlRuta, LIBXML_NONET)) {
            throw new RuntimeException('No se puede leer el XML sin timbre.');
        }
        $xpath = new DOMXPath($xml);
        $totalXml = (float) $xml->documentElement->getAttribute('Total');
        $timbres = $xpath->query('//*[local-name()="TimbreFiscalDigital"]')->length;
        $tasaIvaRetenida = array_map(
            static fn(DOMNode $nodo): string => $nodo->attributes->getNamedItem('TasaOCuota')?->nodeValue ?? '',
            iterator_to_array($xpath->query('//*[local-name()="Concepto"]/*[local-name()="Impuestos"]/*[local-name()="Retenciones"]/*[local-name()="Retencion"][@Impuesto="002"]'))
        );
        $fila = $db->query('SELECT usuario_crea, uuid, status, total_factura, retencion_isr_tasa, retencion_iva_tasa, retencion_transporte FROM facturas WHERE id = ' . $id)->fetch();
        $ok = abs((float) $fila['total_factura'] - $esperado) < 0.01
            && abs($totalXml - $esperado) < 0.01
            && $revalidado['valido']
            && abs((float) $revalidado['comprobante']['total'] - $esperado) < 0.01
            && count($pendiente['partidas']) === count($entrada['partidas'])
            && (int) $fila['usuario_crea'] === 10054
            && (string) $fila['status'] === 'Pendiente'
            && trim((string) $fila['uuid']) === ''
            && $timbres === 0
            && (float) $fila['retencion_isr_tasa'] === 0.0
            && (float) $fila['retencion_iva_tasa'] === ($entrada['incluir_retencion_iva'] ? 4.0 : 0.0)
            && $fila['retencion_transporte'] === ($entrada['incluir_retencion_iva'] ? 'Si' : 'No')
            && ($entrada['incluir_retencion_iva'] ? ($tasaIvaRetenida !== [] && count(array_unique($tasaIvaRetenida)) === 1 && $tasaIvaRetenida[0] === '0.040000') : $tasaIvaRetenida === []);
        $resultados[] = ['caso' => $nombre, 'empresa' => $empresa, 'id' => $id, 'folio' => $pendiente['folio'], 'esperado' => $esperado, 'db' => (float) $fila['total_factura'], 'xml' => $totalXml, 'partidas' => count($pendiente['partidas']), 'resultado' => $ok ? 'OK' : 'FALLO'];
    } catch (Throwable $error) {
        $resultados[] = ['caso' => $nombre, 'empresa' => $empresa, 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }
}

if ($modoEditar && count(array_filter($resultados, static fn(array $fila): bool => $fila['resultado'] !== 'OK')) === 0) {
    $editar = static function (int $id, callable $cambio, callable $comprobar, string $nombre) use ($db, &$resultados): void {
        try {
            $administrador = new FacturaPendienteAdministrador($db, 102);
            $antes = $administrador->obtener($id);
            $entrada = array_replace($antes, [
                'incluir_retencion_isr' => false,
                'incluir_retencion_iva' => (float) $antes['retencion_iva_tasa'] > 0,
            ]);
            $cambio($entrada);
            $administrador->guardar($id, $entrada);
            $despues = $administrador->obtener($id);
            $comprobar($despues);
            $resultados[] = ['caso' => $nombre, 'id' => $id, 'folio' => $despues['folio'], 'resultado' => 'OK'];
        } catch (Throwable $error) {
            $resultados[] = ['caso' => $nombre, 'id' => $id, 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
        }
    };
    $editar(138443,
        static function (array &$entrada): void {
            $entrada['partidas'][0]['descripcion'] = '[PRUEBA LOCAL, NO TIMBRAR] Retención IVA 4% editada';
        },
        static function (array $despues): void {
            if ($despues['partidas'][0]['descripcion'] !== '[PRUEBA LOCAL, NO TIMBRAR] Retención IVA 4% editada'
                || (float) $despues['retencion_iva_tasa'] !== 4.0
                || $despues['retencion_transporte'] !== 'Si') {
                throw new RuntimeException('No se conservó la descripción o la retención IVA.');
            }
        },
        'Retomar avanzada y guardar descripción con IVA retenido 4%');
    $editar(138450,
        static function (array &$entrada) use ($item): void {
            $entrada['partidas'] = [$entrada['partidas'][0], $item(4076, 1, 500, 'Concepto B reemplazado')];
        },
        static function (array $despues): void {
            if (count($despues['partidas']) !== 2
                || $despues['partidas'][1]['descripcion'] !== '[PRUEBA LOCAL, NO TIMBRAR] Concepto B reemplazado'
                || (float) $despues['retencion_iva_tasa'] !== 4.0
                || $despues['retencion_transporte'] !== 'Si') {
                throw new RuntimeException('No se conservó el concepto reemplazado o la retención IVA.');
            }
        },
        'Retomar avanzada y reemplazar un concepto');
    try {
        $administrador = new FacturaPendienteAdministrador($db, 102);
        $antes = $administrador->obtener(138445);
        $sinRetencion = array_replace($antes, ['incluir_retencion_isr' => false, 'incluir_retencion_iva' => false]);
        $sinRetencion['partidas'][0]['descripcion'] = '[PRUEBA LOCAL, NO TIMBRAR] PPD retención IVA alternada';
        $administrador->guardar(138445, $sinRetencion);
        $intermedio = $administrador->obtener(138445);
        if ((float) $intermedio['retencion_iva_tasa'] !== 0.0 || $intermedio['retencion_transporte'] !== 'No'
            || abs((float) $db->query('SELECT total_factura FROM facturas WHERE id = 138445')->fetchColumn() - 2320.0) > 0.01) {
            throw new RuntimeException('Al apagar la retención el total no volvió a 2320.');
        }
        $conRetencion = array_replace($intermedio, ['incluir_retencion_isr' => false, 'incluir_retencion_iva' => true]);
        $administrador->guardar(138445, $conRetencion);
        $final = $administrador->obtener(138445);
        $fila = $db->query('SELECT total_factura, status_pago FROM facturas WHERE id = 138445')->fetch();
        if ((float) $final['retencion_iva_tasa'] !== 4.0 || $final['retencion_transporte'] !== 'Si'
            || abs((float) $fila['total_factura'] - 2240.0) > 0.01
            || $fila['status_pago'] !== 'No Pagado') {
            throw new RuntimeException('No se restauraron 4%, el total o el estado PPD.');
        }
        $resultados[] = ['caso' => 'Retomar PPD y alternar retención IVA 0% → 4%', 'id' => 138445,
            'esperado' => ['sin_retencion' => 2320, 'con_retencion' => 2240],
            'obtenido' => ['sin_retencion' => 2320, 'con_retencion' => (float) $fila['total_factura']], 'resultado' => 'OK'];
    } catch (Throwable $error) {
        $resultados[] = ['caso' => 'Retomar PPD y alternar retención IVA 0% → 4%', 'id' => 138445,
            'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }
}

echo json_encode($resultados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(count(array_filter($resultados, static fn(array $fila): bool => $fila['resultado'] !== 'OK')) > 0 ? 1 : 0);
