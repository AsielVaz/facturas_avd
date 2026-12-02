<?php

declare(strict_types=1);

// Prueba local: las dos tablas de escritura son TEMPORARY y desaparecen al cerrar la conexión.
// Nunca llama al PAC ni a un servicio de timbrado.
require_once dirname(__DIR__) . '/api/FacturaCreacionAdministrador.php';
require_once dirname(__DIR__) . '/api/FacturaPendienteAdministrador.php';

SesionEmpresa::iniciar();
$_SESSION['auth_usuario_id'] = 10054;
$_SESSION['auth_tipo'] = 'administrador_b';
$_SESSION['usuario_id'] = 10054;

$db = Conexion::obtener();
$directorioXml = dirname(__DIR__) . '/xml/sinfirma';
$baseId = random_int(1800000000, 1899999000);
$existe = $db->prepare('SELECT 1 FROM facturas WHERE id BETWEEN :inicio AND :fin LIMIT 1');
$existe->execute([':inicio' => $baseId, ':fin' => $baseId + 100]);
if ($existe->fetchColumn()) {
    throw new RuntimeException('El rango de identificadores de prueba ya existe en la base real.');
}
for ($id = $baseId; $id <= $baseId + 100; $id++) {
    if (is_file($directorioXml . '/XML-factura-' . $id . '.xml')) {
        throw new RuntimeException('El rango de prueba coincide con un XML existente.');
    }
}

$crearTablaTemporal = static function (PDO $db, string $tabla): void {
    $definicion = $db->query('SHOW CREATE TABLE `' . $tabla . '`')->fetch(PDO::FETCH_ASSOC)['Create Table'];
    $definicion = preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $definicion, 1);
    if (!str_starts_with($definicion, 'CREATE TEMPORARY TABLE ')) {
        throw new RuntimeException('No se pudo aislar la tabla ' . $tabla);
    }
    $db->exec($definicion);
};
$crearTablaTemporal($db, 'facturas');
$crearTablaTemporal($db, 'detalle_factura');
$db->exec('ALTER TABLE facturas AUTO_INCREMENT = ' . $baseId);

$catalogos = (new FacturacionAdministrador($db, 102))->obtenerCatalogos();
$catalogoId = static function (string $grupo, string $clave) use ($catalogos): int {
    foreach ($catalogos[$grupo] as $fila) {
        if ((string) $fila['clave'] === $clave) {
            return (int) $fila['id'];
        }
    }
    throw new RuntimeException("Falta {$grupo}/{$clave} en los catálogos locales.");
};
$partida = static fn(int $conceptoId, int $cantidad, float $precio, int $detalleId = 0): array => [
    'concepto_id' => $conceptoId,
    'detalle_id' => $detalleId,
    'cantidad' => $cantidad,
    'precio_unitario' => $precio,
    'descripcion' => 'Prueba local de cálculo',
    'descuento' => 0,
];
$datos = static function (string $tipo, string $metodo, string $forma, string $ivaModo, array $partidas,
    bool $retenerIsr = false, bool $retenerIva = false) use ($catalogoId): array {
    return [
        'cliente_id' => 13,
        'perfil_id' => 3696,
        'tipo_factura' => $tipo,
        'moneda_id' => $catalogoId('monedas', 'MXN'),
        'tipo_cambio' => 1,
        'metodo_pago_id' => $catalogoId('metodos_pago', $metodo),
        'forma_pago_id' => $catalogoId('formas_pago', $forma),
        'uso_cfdi' => 'G03',
        'exportacion' => '01',
        'iva_modo' => $ivaModo,
        'incluir_retencion_isr' => $retenerIsr,
        'incluir_retencion_iva' => $retenerIva,
        'retencion_isr_tasa' => $retenerIsr ? 10 : 0,
        'retencion_iva_tasa' => $retenerIva ? 10.6667 : 0,
        'partidas' => $partidas,
    ];
};
$igual = static function (float $real, float $esperado, string $campo): void {
    if (abs($real - $esperado) > 0.009) {
        throw new RuntimeException("{$campo}: esperado {$esperado}, obtenido {$real}");
    }
};
$afirmar = static function (bool $condicion, string $mensaje): void {
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
};
$leerXml = static function (int $id) use ($directorioXml): array {
    $ruta = $directorioXml . '/XML-factura-' . $id . '.xml';
    $documento = new DOMDocument();
    if (!is_file($ruta) || !$documento->load($ruta)) {
        throw new RuntimeException('Falta el XML sin timbre de la prefactura ' . $id);
    }
    $xpath = new DOMXPath($documento);
    $objetos = [];
    foreach ($xpath->query('/*[local-name()="Comprobante"]/*[local-name()="Conceptos"]/*[local-name()="Concepto"]') as $nodo) {
        $objetos[] = $nodo->getAttribute('ObjetoImp');
    }
    return [
        'subtotal' => (float) $xpath->evaluate('string(/*[local-name()="Comprobante"]/@SubTotal)'),
        'total' => (float) $xpath->evaluate('string(/*[local-name()="Comprobante"]/@Total)'),
        'metodo' => (string) $xpath->evaluate('string(/*[local-name()="Comprobante"]/@MetodoPago)'),
        'forma' => (string) $xpath->evaluate('string(/*[local-name()="Comprobante"]/@FormaPago)'),
        'tipo_cambio' => (string) $xpath->evaluate('string(/*[local-name()="Comprobante"]/@TipoCambio)'),
        'exportacion' => (string) $xpath->evaluate('string(/*[local-name()="Comprobante"]/@Exportacion)'),
        'retenciones_iva_tasas' => array_map(
            static fn(DOMNode $nodo): string => $nodo->attributes->getNamedItem('TasaOCuota')?->nodeValue ?? '',
            iterator_to_array($xpath->query('//*[local-name()="Concepto"]/*[local-name()="Impuestos"]/*[local-name()="Retenciones"]/*[local-name()="Retencion"][@Impuesto="002"]'))
        ),
        'objetos' => $objetos,
        'timbre' => $xpath->query('//*[local-name()="TimbreFiscalDigital"]')->length,
    ];
};

$casos = [
    ['nombre' => 'Sencilla PUE, IVA 16%, neto', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 2, 2000)]),
        'esperado' => [4000, 640, 4640, ['02']]],
    ['nombre' => 'Sencilla, IVA 0% sobre concepto gravado', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '0', [$partida(4076, 2, 2000)]),
        'esperado' => [4000, 0, 4000, ['02']]],
    ['nombre' => 'Sencilla, mezcla IVA 16%, IVA 0% y no objeto', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', 'concepto', [$partida(4076, 2, 2000), $partida(2705, 2, 500), $partida(1937, 1, 300)]),
        'esperado' => [5300, 640, 5940, ['02', '02', '01']]],
    ['nombre' => 'Sencilla, precio total con IVA incluido', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 2, round(1160 / 1.16, 6))]),
        'esperado' => [2000, 320, 2320, ['02']]],
    ['nombre' => 'Sencilla, descuento antes de IVA', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [array_replace($partida(4076, 2, 2000), ['descuento' => 400])]),
        'esperado' => [4000, 576, 4176, ['02']]],
    ['nombre' => 'Avanzada PUE, IVA 16% con ISR e IVA retenidos', 'empresa' => 102,
        'datos' => $datos('completa', 'PUE', '01', '16', [$partida(4076, 1, 2000)], true, true),
        'esperado' => [2000, 320, 2040, ['02']]],
    ['nombre' => 'Avanzada PPD con forma 99', 'empresa' => 102,
        'datos' => $datos('completa', 'PPD', '99', '16', [$partida(4076, 1, 2000)]),
        'esperado' => [2000, 320, 2320, ['02']]],
    ['nombre' => 'Avanzada, concepto no objeto y retenciones activadas', 'empresa' => 102,
        'datos' => $datos('completa', 'PUE', '01', '16', [$partida(1937, 1, 300)], true, true),
        'esperado' => [300, 0, 300, ['01']]],
    ['nombre' => 'Avanzada, concepto que no causa impuesto', 'empresa' => 124,
        'datos' => $datos('completa', 'PUE', '01', '16', [$partida(5191, 1, 1000), $partida(2734, 1, 5000)]),
        'esperado' => [6000, 160, 6160, ['02', '04']]],
    ['nombre' => 'Catálogo inconsistente: aplica IVA sí y ObjetoImp local 0', 'empresa' => 141,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4707, 1, 10000)]),
        'esperado' => [10000, 1600, 11600, ['02']]],
    ['nombre' => 'Sencilla, precio con tres decimales y tres unidades', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 3, 2000.125)]),
        'esperado' => [6000.38, 960.06, 6960.44, ['02']]],
    ['nombre' => 'Sencilla, precio total con centavo e IVA inverso', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 2, round(1160.005 / 1.16, 6))]),
        'esperado' => [2000.01, 320, 2320.01, ['02']]],
    ['nombre' => 'Sencilla, IVA 16% sobre concepto originalmente al 0%', 'empresa' => 102,
        'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 1, 2000), $partida(2705, 1, 500), $partida(1937, 1, 300)]),
        'esperado' => [2800, 400, 3200, ['02', '02', '01']]],
    ['nombre' => 'Avanzada, solo ISR retenido', 'empresa' => 102,
        'datos' => $datos('completa', 'PUE', '01', '16', [$partida(4076, 1, 2000)], true, false),
        'esperado' => [2000, 320, 2120, ['02']]],
    ['nombre' => 'Avanzada, solo IVA retenido', 'empresa' => 102,
        'datos' => $datos('completa', 'PUE', '01', '16', [$partida(4076, 1, 2000)], false, true),
        'esperado' => [2000, 320, 2240, ['02']]],
    ['nombre' => 'Avanzada, IVA trasladado 0% y ambas retenciones', 'empresa' => 102,
        'datos' => $datos('completa', 'PUE', '01', '0', [$partida(4076, 1, 2000)], true, true),
        'esperado' => [2000, 0, 1720, ['02']]],
    ['nombre' => 'Avanzada USD, tipo de cambio 20', 'empresa' => 102,
        'datos' => array_replace($datos('completa', 'PUE', '01', '16', [$partida(4076, 1, 2000)]),
            ['moneda_id' => $catalogoId('monedas', 'USD'), 'tipo_cambio' => 20]),
        'esperado' => [2000, 320, 2320, ['02']]],
    ['nombre' => 'Avanzada, IVA según concepto con concepto 16%', 'empresa' => 102,
        'datos' => $datos('completa', 'PUE', '01', 'concepto', [$partida(4076, 1, 2000)]),
        'esperado' => [2000, 320, 2320, ['02']]],
    ['nombre' => 'Avanzada con exportación 02', 'empresa' => 102,
        'datos' => array_replace($datos('completa', 'PUE', '01', '16', [$partida(4076, 1, 2000)]),
            ['exportacion' => '02']),
        'esperado' => [2000, 320, 2320, ['02']]],
];

$reporte = [];
$ids = [];
try {
    foreach ($casos as $caso) {
        try {
            $empresa = $caso['empresa'];
            $facturacion = new FacturacionAdministrador($db, $empresa);
            $resultado = $facturacion->validarBorrador($caso['datos']);
            $afirmar($resultado['valido'], implode('; ', $resultado['errores']));
            [$subtotal, $iva, $total, $objetos] = $caso['esperado'];
            $igual((float) $resultado['comprobante']['subtotal'], $subtotal, 'subtotal validado');
            $igual((float) $resultado['comprobante']['iva'], $iva, 'IVA validado');
            $igual((float) $resultado['comprobante']['total'], $total, 'total validado');

            if ($caso['nombre'] === 'Sencilla, descuento antes de IVA') {
                try {
                    (new FacturaCreacionAdministrador($db, $empresa))->guardarFactura($caso['datos']);
                    throw new RuntimeException('Se guardó un descuento por partida que no puede recuperarse.');
                } catch (FacturaCreacionValidacionException $error) {
                    $afirmar(str_contains($error->getMessage() . ' ' . implode(' ', $error->errores), 'no permite guardar descuentos'),
                        'No se explicó por qué se rechazó el descuento general.');
                    $reporte[] = ['caso' => 'Rechazar descuento general no almacenable', 'resultado' => 'OK',
                        'esperado' => 'rechazo antes de crear prefactura', 'obtenido' => $error->errores];
                    continue;
                }
            }

            $creada = (new FacturaCreacionAdministrador($db, $empresa))->guardarFactura($caso['datos']);
            $id = (int) $creada['id'];
            $ids[] = $id;
            $pendiente = (new FacturaPendienteAdministrador($db, $empresa))->obtener($id);
            $afirmar(count($pendiente['partidas']) === count($caso['datos']['partidas']), 'No se recuperaron todas las partidas.');
            $afirmar((int) $pendiente['perfil_id'] === 3696, 'El perfil fiscal no se conservó.');
            $afirmar($pendiente['tipo_factura'] === $caso['datos']['tipo_factura'], 'No se conservó el tipo de factura seleccionado.');
            $afirmar($pendiente['retencion_transporte'] === ($caso['datos']['incluir_retencion_iva'] ? 'Si' : 'No'),
                'No se conservó la selección de retención de IVA.');
            foreach (['metodo_pago_id', 'forma_pago_id', 'moneda_id', 'uso_cfdi'] as $campo) {
                $afirmar((string) $pendiente[$campo] === (string) $caso['datos'][$campo], 'No se conservó ' . $campo . '.');
            }
            foreach ($caso['datos']['partidas'] as $indice => $entrada) {
                $cargada = $pendiente['partidas'][$indice];
                $afirmar((int) $cargada['concepto_id'] === $entrada['concepto_id'], 'Cambió el concepto de la partida ' . ($indice + 1));
                $igual((float) $cargada['cantidad'], (float) $entrada['cantidad'], 'cantidad de la partida ' . ($indice + 1));
                $igual((float) $cargada['precio_unitario'], (float) $entrada['precio_unitario'], 'precio de la partida ' . ($indice + 1));
                $afirmar($cargada['descripcion'] === $entrada['descripcion'], 'Cambió la descripción de la partida ' . ($indice + 1));
            }
            $xml = $leerXml($id);
            $igual($xml['subtotal'], $subtotal, 'subtotal XML');
            $igual($xml['total'], $total, 'total XML');
            $afirmar($xml['objetos'] === $objetos, 'ObjetoImp XML distinto del esperado.');
            if ($caso['datos']['incluir_retencion_iva'] && in_array('02', $objetos, true)) {
                $igual((float) $pendiente['retencion_iva_tasa'], 4, 'tasa de IVA retenido en DB');
                $afirmar($xml['retenciones_iva_tasas'] !== [] && count(array_unique($xml['retenciones_iva_tasas'])) === 1
                    && $xml['retenciones_iva_tasas'][0] === '0.040000', 'La retención de IVA en XML no es del 4%.');
            }
            $afirmar($xml['timbre'] === 0, 'Se detectó un timbre fiscal en el XML.');
            $consulta = $db->prepare('SELECT uuid, status, status_pago, total_factura, xml_subtotal, xml_total, retencion_transporte FROM facturas WHERE id = ?');
            $consulta->execute([$id]);
            $fila = $consulta->fetch();
            $afirmar(trim((string) $fila['uuid']) === '' && $fila['status'] === 'Pendiente', 'La factura no quedó pendiente y sin timbrar.');
            $afirmar($fila['retencion_transporte'] === ($caso['datos']['incluir_retencion_iva'] ? 'Si' : 'No'),
                'La bandera de retención IVA en DB es incorrecta.');
            $afirmar($fila['status_pago'] === ($caso['datos']['metodo_pago_id'] === $catalogoId('metodos_pago', 'PPD') ? 'No Pagado' : 'Pagado'), 'Estado de pago incorrecto.');
            $igual((float) $fila['total_factura'], $total, 'total en DB');
            $igual((float) $fila['xml_subtotal'], $subtotal, 'subtotal en DB');
            $igual((float) $fila['xml_total'], $total, 'total XML en DB');
            if ((float) ($resultado['comprobante']['descuento'] ?? 0) === 0.0) {
                $datosReabiertos = array_replace($pendiente, [
                    'tipo_factura' => $caso['datos']['tipo_factura'],
                ]);
                $revalidado = (new FacturaPendienteAdministrador($db, $empresa))->validar($id, $datosReabiertos);
                $afirmar($revalidado['valido'], 'La prefactura reabierta dejó de ser válida: ' . implode('; ', $revalidado['errores']));
                if (abs((float) $revalidado['comprobante']['total'] - $total) > 0.009) {
                    throw new RuntimeException('total al reabrir esperado ' . $total . ', obtenido ' . $revalidado['comprobante']['total']
                        . '; iva_modo=' . $pendiente['iva_modo']
                        . '; objetos=' . json_encode(array_column($revalidado['partidas'], 'objeto_impuesto'))
                        . '; tasas=' . json_encode(array_column($revalidado['partidas'], 'tasa_iva')));
                }
            }
            $reporte[] = ['caso' => $caso['nombre'], 'resultado' => 'OK', 'id_temporal' => $id,
                'esperado' => compact('subtotal', 'iva', 'total'),
                'obtenido' => ['subtotal' => $resultado['comprobante']['subtotal'], 'iva' => $resultado['comprobante']['iva'], 'total' => $resultado['comprobante']['total']]];
        } catch (Throwable $error) {
            $reporte[] = ['caso' => $caso['nombre'], 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
        }
    }

    // La bandera Si/No manda al reabrir, aunque una tasa histórica contradiga su valor.
    $id = 0;
    try {
        $id = (int) $reporte[6]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        $db->exec("UPDATE facturas SET retencion_transporte = 'No', retencion_iva_tasa = 4 WHERE id = {$id}");
        $sinRetencion = $administrador->obtener($id);
        $afirmar($sinRetencion['incluir_retencion_iva'] === false, 'No debe marcar la retención aunque la tasa histórica sea 4.');
        $validacionSin = $administrador->validar($id, $sinRetencion);
        $afirmar($validacionSin['valido'], implode('; ', $validacionSin['errores']));
        $igual((float) $validacionSin['comprobante']['total'], 2320, 'total con bandera No');

        $db->exec("UPDATE facturas SET retencion_transporte = 'Si', retencion_iva_tasa = 0 WHERE id = {$id}");
        $conRetencion = $administrador->obtener($id);
        $afirmar($conRetencion['incluir_retencion_iva'] === true, 'Si debe marcar la retención aunque la tasa histórica sea 0.');
        $validacionCon = $administrador->validar($id, $conRetencion);
        $afirmar($validacionCon['valido'], implode('; ', $validacionCon['errores']));
        $igual((float) $validacionCon['comprobante']['total'], 2240, 'total con bandera Si');
        $reporte[] = ['caso' => 'Reabrir retención IVA según retencion_transporte', 'resultado' => 'OK',
            'esperado' => ['No' => 2320, 'Si' => 2240],
            'obtenido' => ['No' => $validacionSin['comprobante']['total'], 'Si' => $validacionCon['comprobante']['total']]];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Reabrir retención IVA según retencion_transporte', 'resultado' => 'FALLO',
            'detalle' => $error->getMessage()];
    } finally {
        if (isset($id) && $id > 0) {
            $db->exec("UPDATE facturas SET retencion_transporte = 'No', retencion_iva_tasa = 0 WHERE id = {$id}");
        }
    }

    try {
        $id = (int) $reporte[16]['id_temporal'];
        $pendiente = (new FacturaPendienteAdministrador($db, 102))->obtener($id);
        $xml = $leerXml($id);
        $afirmar((float) $xml['tipo_cambio'] === 20.0, 'El XML original no contiene el tipo de cambio 20.');
        $reporte[] = ['caso' => 'Reabrir USD y conservar tipo de cambio',
            'resultado' => isset($pendiente['tipo_cambio']) && (float) $pendiente['tipo_cambio'] === 20.0 ? 'OK' : 'FALLO',
            'esperado' => 20, 'obtenido' => $pendiente['tipo_cambio'] ?? 'no guardado; formulario usa 1'];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Reabrir USD y conservar tipo de cambio', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }
    try {
        $id = (int) $reporte[17]['id_temporal'];
        $pendiente = (new FacturaPendienteAdministrador($db, 102))->obtener($id);
        $reporte[] = ['caso' => 'Reabrir IVA según concepto con tasa única 16%',
            'resultado' => $pendiente['iva_modo'] === 'concepto' ? 'OK' : 'FALLO',
            'esperado' => 'concepto', 'obtenido' => $pendiente['iva_modo']];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Reabrir IVA según concepto con tasa única 16%', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }
    try {
        $id = (int) $reporte[18]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        $pendiente = $administrador->obtener($id);
        $xmlAntes = $leerXml($id);
        $afirmar($xmlAntes['exportacion'] === '02', 'El XML original no contiene Exportación 02.');
        $edicion = $casos[18]['datos'];
        $edicion['huella'] = $pendiente['huella'];
        $edicion['exportacion'] = $pendiente['exportacion'];
        $edicion['partidas'][0]['detalle_id'] = $pendiente['partidas'][0]['detalle_id'];
        $edicion['partidas'][0]['descripcion'] = 'Edición de descripción sin cambiar exportación';
        $administrador->guardar($id, $edicion);
        $xmlDespues = $leerXml($id);
        $reporte[] = ['caso' => 'Editar exportación 02 sin cambiarla',
            'resultado' => $xmlDespues['exportacion'] === '02' ? 'OK' : 'FALLO',
            'esperado' => '02', 'obtenido' => $xmlDespues['exportacion']];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Editar exportación 02 sin cambiarla', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    // Reabrir la prefactura mixta, cambiar cantidad, agregar una partida y quitar otra.
    try {
        $id = (int) $reporte[2]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        $antes = $administrador->obtener($id);
        $original = $antes['partidas'];
        $edicion = $casos[2]['datos'];
        $edicion['huella'] = $antes['huella'];
        $edicion['partidas'] = [
            $partida(4076, 3, 2000, (int) $original[0]['detalle_id']),
            $partida(2705, 2, 500, (int) $original[1]['detalle_id']),
            $partida(4076, 1, 1500),
        ];
        $guardada = $administrador->guardar($id, $edicion);
        $despues = $administrador->obtener($id);
        $afirmar($guardada['resultado']['persistido'] === true, 'El guardado no confirmó persistencia.');
        $afirmar(count($despues['partidas']) === 3, 'No se guardaron la adición y eliminación de partidas.');
        $afirmar((int) $despues['partidas'][0]['detalle_id'] === (int) $original[0]['detalle_id'], 'No se conservó la primera partida.');
        $afirmar((int) $despues['partidas'][2]['detalle_id'] > 0, 'La nueva partida no recibió ID.');
        $igual((float) $guardada['resultado']['comprobante']['subtotal'], 8500, 'subtotal editado');
        $igual((float) $guardada['resultado']['comprobante']['iva'], 1200, 'IVA editado');
        $igual((float) $guardada['resultado']['comprobante']['total'], 9700, 'total editado');
        $xml = $leerXml($id);
        $igual($xml['total'], 9700, 'total XML editado');
        $afirmar($xml['objetos'] === ['02', '02', '02'], 'El XML editado no contiene las tres partidas esperadas.');
        $reporte[] = ['caso' => 'Retomar edición: cambiar cantidad, agregar y eliminar conceptos', 'resultado' => 'OK',
            'esperado' => ['subtotal' => 8500, 'iva' => 1200, 'total' => 9700, 'partidas' => 3],
            'obtenido' => ['subtotal' => $guardada['resultado']['comprobante']['subtotal'], 'iva' => $guardada['resultado']['comprobante']['iva'], 'total' => $guardada['resultado']['comprobante']['total'], 'partidas' => count($despues['partidas'])]];

        try {
            $administrador->guardar($id, $edicion);
            throw new RuntimeException('Se aceptó una huella obsoleta.');
        } catch (FacturaPendienteValidacionException $error) {
            $reporte[] = ['caso' => 'Bloqueo de edición con datos obsoletos', 'resultado' => 'OK',
                'esperado' => 'rechazo sin cambiar la prefactura', 'obtenido' => $error->getMessage()];
        }
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Retomar edición', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    // Editar una avanzada y comprobar que se quitan las retenciones del XML y la base.
    try {
        $id = (int) $reporte[5]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        $antes = $administrador->obtener($id);
        $edicion = $casos[5]['datos'];
        $edicion['huella'] = $antes['huella'];
        $edicion['incluir_retencion_isr'] = false;
        $edicion['incluir_retencion_iva'] = false;
        $edicion['retencion_isr_tasa'] = 0;
        $edicion['retencion_iva_tasa'] = 0;
        $edicion['partidas'] = [$partida(4076, 2, 2000, (int) $antes['partidas'][0]['detalle_id'])];
        $guardada = $administrador->guardar($id, $edicion);
        $despues = $administrador->obtener($id);
        $afirmar((int) $despues['partidas'][0]['cantidad'] === 2, 'No se conservó la cantidad editada.');
        $afirmar($despues['retencion_transporte'] === 'No', 'Al quitar la retención de IVA no se actualizó la bandera.');
        $igual((float) $guardada['resultado']['comprobante']['subtotal'], 4000, 'subtotal avanzado editado');
        $igual((float) $guardada['resultado']['comprobante']['iva'], 640, 'IVA avanzado editado');
        $igual((float) $guardada['resultado']['comprobante']['total'], 4640, 'total avanzado editado');
        $xml = $leerXml($id);
        $igual($xml['total'], 4640, 'total XML avanzado editado');
        $reporte[] = ['caso' => 'Retomar avanzada: cambiar cantidad y quitar retenciones', 'resultado' => 'OK',
            'esperado' => ['subtotal' => 4000, 'iva' => 640, 'total' => 4640, 'partidas' => 1],
            'obtenido' => ['subtotal' => $guardada['resultado']['comprobante']['subtotal'], 'iva' => $guardada['resultado']['comprobante']['iva'], 'total' => $guardada['resultado']['comprobante']['total'], 'partidas' => count($despues['partidas'])]];
        $modoAvanzadoAlReabrir = $despues['tipo_factura'] === 'completa';
        $reporte[] = ['caso' => 'Conservar modo avanzado al reabrir PUE sin retenciones',
            'resultado' => $modoAvanzadoAlReabrir ? 'OK' : 'FALLO',
            'esperado' => 'avanzada', 'obtenido' => $modoAvanzadoAlReabrir ? 'avanzada' : 'sencilla'];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Retomar avanzada', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    try {
        $id = (int) $reporte[6]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        foreach ([['PUE', '01', 'Pagado'], ['PPD', '99', 'No Pagado']] as [$metodo, $forma, $estado]) {
            $antes = $administrador->obtener($id);
            $edicion = $casos[6]['datos'];
            $edicion['huella'] = $antes['huella'];
            $edicion['metodo_pago_id'] = $catalogoId('metodos_pago', $metodo);
            $edicion['forma_pago_id'] = $catalogoId('formas_pago', $forma);
            $edicion['partidas'][0]['detalle_id'] = $antes['partidas'][0]['detalle_id'];
            $administrador->guardar($id, $edicion);
            $despues = $administrador->obtener($id);
            $xml = $leerXml($id);
            $afirmar($despues['status_pago'] === $estado, 'Estado de pago incorrecto tras cambiar a ' . $metodo);
            $afirmar($xml['metodo'] === $metodo && $xml['forma'] === $forma, 'El XML no reflejó el método y forma ' . $metodo . '/' . $forma);
            $igual($xml['total'], 2320, 'total después de cambiar método de pago');
            $reporte[] = ['caso' => 'Editar avanzada: cambiar método de pago a ' . $metodo,
                'resultado' => 'OK', 'esperado' => ['metodo' => $metodo, 'forma' => $forma, 'estado' => $estado, 'total' => 2320],
                'obtenido' => ['metodo' => $xml['metodo'], 'forma' => $xml['forma'], 'estado' => $despues['status_pago'], 'total' => $xml['total']]];
        }
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Editar método de pago', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    try {
        $id = (int) $reporte[0]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        foreach ([['0', 4000], ['16', 4640]] as [$ivaModo, $totalEsperado]) {
            $antes = $administrador->obtener($id);
            $edicion = $casos[0]['datos'];
            $edicion['huella'] = $antes['huella'];
            $edicion['iva_modo'] = $ivaModo;
            $edicion['partidas'][0]['detalle_id'] = $antes['partidas'][0]['detalle_id'];
            $edicion['partidas'][0]['descripcion'] = 'Descripción editada con acento: conexión';
            $administrador->guardar($id, $edicion);
            $despues = $administrador->obtener($id);
            $xml = $leerXml($id);
            $igual($xml['total'], $totalEsperado, 'total al editar IVA ' . $ivaModo);
            $modoEsperado = $ivaModo === '16' ? 'concepto' : $ivaModo;
            $afirmar($despues['iva_modo'] === $modoEsperado, 'No se conservó el tratamiento fiscal de IVA ' . $ivaModo);
            $afirmar($despues['partidas'][0]['descripcion'] === $edicion['partidas'][0]['descripcion'], 'No se conservó la descripción editada.');
            $reporte[] = ['caso' => 'Editar sencilla: IVA ' . $ivaModo . '% y descripción',
                'resultado' => 'OK', 'esperado' => ['total' => $totalEsperado, 'iva_modo' => $modoEsperado],
                'obtenido' => ['total' => $xml['total'], 'iva_modo' => $despues['iva_modo']]];
        }
        foreach (['completa', 'sencilla'] as $tipo) {
            $antes = $administrador->obtener($id);
            $edicion = $casos[0]['datos'];
            $edicion['huella'] = $antes['huella'];
            $edicion['tipo_factura'] = $tipo;
            $edicion['partidas'][0]['detalle_id'] = $antes['partidas'][0]['detalle_id'];
            $administrador->guardar($id, $edicion);
            $despues = $administrador->obtener($id);
            $afirmar($despues['tipo_factura'] === $tipo, 'No se conservó el cambio a ' . $tipo);
            $reporte[] = ['caso' => 'Editar tipo de factura a ' . $tipo,
                'resultado' => 'OK', 'esperado' => $tipo, 'obtenido' => $despues['tipo_factura']];
        }
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Editar modo de IVA', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    try {
        $id = (int) $db->query('SELECT id FROM facturas WHERE razon = 124 ORDER BY id LIMIT 1')->fetchColumn();
        $afirmar($id > 0, 'No se encontró la prefactura temporal con ObjetoImp 04.');
        $administrador = new FacturaPendienteAdministrador($db, 124);
        $antes = $administrador->obtener($id);
        $edicion = $casos[8]['datos'];
        $edicion['huella'] = $antes['huella'];
        foreach ($edicion['partidas'] as $indice => &$partidaEditar) {
            $partidaEditar['detalle_id'] = $antes['partidas'][$indice]['detalle_id'];
        }
        unset($partidaEditar);
        $edicion['partidas'][0]['descripcion'] = 'Descripción modificada; impuestos intactos';
        $edicion['iva_modo'] = $antes['iva_modo'];
        $administrador->guardar($id, $edicion);
        $xml = $leerXml($id);
        $reporte[] = ['caso' => 'Guardar edición de ObjetoImp 04 sin cambiar impuestos',
            'resultado' => abs($xml['total'] - 6160) < 0.009 && $xml['objetos'] === ['02', '04'] ? 'OK' : 'FALLO',
            'esperado' => ['total' => 6160, 'objetos' => ['02', '04']],
            'obtenido' => ['total' => $xml['total'], 'objetos' => $xml['objetos']]];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Guardar edición de ObjetoImp 04 sin cambiar impuestos', 'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    try {
        $id = (int) $reporte[14]['id_temporal'];
        $administrador = new FacturaPendienteAdministrador($db, 102);
        $pendiente = $administrador->obtener($id);
        $recalculado = $administrador->validar($id, $pendiente);
        $totalGuardado = (float) $db->query('SELECT total_factura FROM facturas WHERE id = ' . $id)->fetchColumn();
        $xml = $leerXml($id);
        $reporte[] = ['caso' => 'Reabrir prefactura con retención IVA 4% desde retencion_transporte',
            'resultado' => $pendiente['retencion_transporte'] === 'Si'
                && $pendiente['incluir_retencion_iva'] === true
                && abs((float) $recalculado['comprobante']['retencion_iva'] - 80) < 0.009
                && abs((float) $recalculado['comprobante']['total'] - 2240) < 0.009
                && abs($totalGuardado - 2240) < 0.009
                && $xml['retenciones_iva_tasas'] === ['0.040000'] ? 'OK' : 'FALLO',
            'esperado' => ['retencion_transporte' => 'Si', 'retencion_iva' => 80, 'total' => 2240],
            'obtenido' => ['retencion_transporte' => $pendiente['retencion_transporte'],
                'retencion_iva' => $recalculado['comprobante']['retencion_iva'],
                'total_guardado' => $totalGuardado, 'total_al_reabrir' => $recalculado['comprobante']['total']]];
    } catch (Throwable $error) {
        $reporte[] = ['caso' => 'Reabrir prefactura con retención IVA 4% desde retencion_transporte',
            'resultado' => 'FALLO', 'detalle' => $error->getMessage()];
    }

    foreach ([
        ['nombre' => 'Concepto de otra empresa', 'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(5191, 1, 1000)])],
        ['nombre' => 'Cantidad cero', 'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 0, 2000)])],
        ['nombre' => 'Cantidad fraccionaria', 'datos' => $datos('sencilla', 'PUE', '01', '16', [array_replace($partida(4076, 1, 2000), ['cantidad' => 1.5])])],
        ['nombre' => 'Precio negativo', 'datos' => $datos('sencilla', 'PUE', '01', '16', [$partida(4076, 1, -1)])],
        ['nombre' => 'Descuento negativo', 'datos' => $datos('sencilla', 'PUE', '01', '16', [array_replace($partida(4076, 1, 2000), ['descuento' => -1])])],
        ['nombre' => 'Descuento mayor al importe', 'datos' => $datos('sencilla', 'PUE', '01', '16', [array_replace($partida(4076, 1, 2000), ['descuento' => 2001])])],
        ['nombre' => 'Descripción vacía', 'datos' => $datos('sencilla', 'PUE', '01', '16', [array_replace($partida(4076, 1, 2000), ['descripcion' => ''])])],
        ['nombre' => 'IVA no reconocido', 'datos' => $datos('sencilla', 'PUE', '01', '8', [$partida(4076, 1, 2000)])],
        ['nombre' => 'Perfil fiscal inexistente', 'datos' => array_replace($datos('sencilla', 'PUE', '01', '16', [$partida(4076, 1, 2000)]), ['perfil_id' => 999999999])],
        ['nombre' => 'PPD con forma de pago distinta de 99', 'datos' => $datos('completa', 'PPD', '01', '16', [$partida(4076, 1, 2000)])],
    ] as $invalido) {
        $r = (new FacturacionAdministrador($db, 102))->validarBorrador($invalido['datos']);
        $reporte[] = ['caso' => 'Rechazo: ' . $invalido['nombre'], 'resultado' => $r['valido'] ? 'FALLO' : 'OK',
            'esperado' => 'no válido', 'obtenido' => $r['errores']];
    }
} finally {
    // El XML no está en una tabla temporal; retiramos solo los archivos de los IDs creados aquí.
    foreach ($ids as $id) {
        $ruta = $directorioXml . '/XML-factura-' . $id . '.xml';
        if (is_file($ruta)) {
            unlink($ruta);
        }
    }
    $db->exec('DROP TEMPORARY TABLE detalle_factura');
    $db->exec('DROP TEMPORARY TABLE facturas');
}

$existe->execute([':inicio' => $baseId, ':fin' => $baseId + 100]);
$archivosRestantes = array_filter($ids, static fn(int $id): bool => is_file($directorioXml . '/XML-factura-' . $id . '.xml'));
$aislado = !$existe->fetchColumn() && $archivosRestantes === [];
$reporte[] = ['caso' => 'Aislamiento y limpieza de pruebas', 'resultado' => $aislado ? 'OK' : 'FALLO',
    'esperado' => 'sin facturas reales ni XML de prueba',
    'obtenido' => $aislado ? 'sin registros ni archivos' : 'quedaron registros o archivos'];

echo json_encode($reporte, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
exit(count(array_filter($reporte, static fn(array $caso): bool => $caso['resultado'] === 'FALLO')) > 0 ? 1 : 0);
