<?php
// ctrl/php/prestamosApi.php — Préstamos de PCs, partes de PCs y mobiliario.

declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../model/php/PrestamoModelo.php';
require_once __DIR__ . '/../../model/php/MobiliarioModelo.php';
require_once __DIR__ . '/../../model/php/InventarioModelo.php';
require_once __DIR__ . '/../../model/php/PendienteModelo.php';

$accion = $_GET['accion'] ?? '';
$pre = new PrestamoModelo();
$inv = new InventarioModelo();
$mob = new MobiliarioModelo();

const PARTE_TXT = ['completa' => '', 'monitor' => 'Monitor', 'teclado' => 'Teclado', 'mouse' => 'Mouse'];
const REGRESO_TXT = ['bueno' => 'bueno', 'regular' => 'con detalles', 'danado' => 'dañado'];

function respuesta(PrestamoModelo $pre, array $extra = []): never
{
    json_out(['ok' => true, 'prestamos' => $pre->listar(), 'personas' => $pre->personas(), 'areas' => $pre->areas()] + $extra);
}

/** Fecha "2026-12-07T14:30" o "2026-12-07 14:30[:00]" → "Y-m-d H:i:s", o null si no es válida. */
function leer_fecha(string $t): ?string
{
    $t = str_replace('T', ' ', trim($t));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $f) {
        $d = DateTime::createFromFormat($f, $t);
        if ($d && $d->format($f) === $t) return $d->format('Y-m-d H:i:s');
    }
    return null;
}

/** Datos del solicitante y la fecha de regreso (comunes a crear y editar). */
function leer_datos(array $d): array
{
    $sol = preg_replace('/\s+/', ' ', texto($d['solicitante'] ?? '', 120));
    if ($sol === '') error_out('Escribe el nombre de quien se lo lleva.');
    $tipo = in_array($d['tipo_solicitante'] ?? '', PrestamoModelo::TIPOS, true) ? $d['tipo_solicitante'] : 'docente';
    $regreso = leer_fecha((string)($d['devolucion_esperada'] ?? ''));
    if (!$regreso) error_out('Elige cuándo debe regresar.');
    return [
        'solicitante' => $sol, 'tipo_solicitante' => $tipo,
        'area' => texto($d['area'] ?? '', 120) ?: null,
        'contacto' => texto($d['contacto'] ?? '', 80) ?: null,
        'observaciones' => texto($d['observaciones'] ?? '', 255) ?: null,
        'devolucion_esperada' => $regreso,
    ];
}

switch ($accion) {

    case 'listar':
        usuario_actual();
        respuesta($pre);

    case 'crear':
        $u = admin_escritura();
        $d = entrada();
        $labId = (int)($d['laboratorio_id'] ?? 0);
        if (!$inv->laboratorio($labId)) error_out('Elige un laboratorio válido.');
        $datos = leer_datos($d) + ['laboratorio_id' => $labId, 'salida' => date('Y-m-d H:i:s')];
        if ($datos['devolucion_esperada'] <= $datos['salida']) error_out('La fecha de regreso debe ser después de ahora.');

        $articulos = [];
        $vistos = [];
        $nNuevos = 0;
        foreach ((array)($d['articulos'] ?? []) as $a) {
            // ¿Pertenece a una PC? (casilla marcada por defecto). Si sí, esa PC queda Fuera de servicio
            // o con Detalle menor mientras está prestado.
            $asociado = !array_key_exists('asociado', $a) || (bool)$a['asociado'];
            $pcEstado = in_array($a['pc_estado'] ?? '', PrestamoModelo::PC_ESTADOS, true) ? $a['pc_estado'] : 'rojo';
            $pcAfectada = null;
            if ($asociado && (int)($a['equipo_afectado_id'] ?? 0)) {
                $pcAfectada = $inv->equipo((int)$a['equipo_afectado_id']);
                if (!$pcAfectada || (int)$pcAfectada['laboratorio_id'] !== $labId) error_out('La PC a la que pertenece un artículo no es de este laboratorio.');
            }
            if (!empty($a['nuevo'])) {
                // "Otro…": artículo que aún no está en el inventario (p. ej. un cable HDMI)
                $tipo = texto($a['nuevo']['tipo'] ?? '', 60);
                if ($tipo === '') error_out('Escribe qué es el artículo nuevo (ej. Cable HDMI).');
                $tipo = $mob->normalizarTipo($tipo);
                if ($asociado && !$pcAfectada) error_out("Elige a qué PC pertenece: $tipo (o desmarca «Pertenece a una PC»).");
                $num = texto($a['nuevo']['num_inventario'] ?? '', 60) ?: null;
                if ($num !== null && $mob->existeNumero($num)) error_out("Ya hay un artículo con el número $num.", 409);
                $k = 'n' . $nNuevos++;
                $art = ['nuevo' => ['tipo' => $tipo, 'num_inventario' => $num, 'descripcion' => texto($a['nuevo']['descripcion'] ?? '', 160) ?: null],
                        'descripcion' => $tipo . ($num ? " $num" : '') . ($pcAfectada ? " de {$pcAfectada['numero']}" : ''),
                        'equipo_afectado_id' => $pcAfectada ? (int)$pcAfectada['id'] : null, 'pc_estado' => $pcEstado];
            } elseif (!empty($a['mobiliario_id'])) {
                $m = $mob->obtener((int)$a['mobiliario_id']);
                if (!$m) error_out('Uno de los artículos ya no existe.', 404);
                if ($m['laboratorio_id'] !== $labId) error_out('Hay artículos de otro laboratorio.');
                if (!array_key_exists('asociado', $a) && !$pcAfectada) {
                    // Sin indicación: se usa la PC a la que está ligado (si tiene).
                    $pcAfectada = !empty($m['equipos']) ? $inv->equipo((int)$m['equipos'][0]) : null;
                    $asociado = (bool)$pcAfectada;
                }
                if ($asociado && !$pcAfectada) error_out("Elige a qué PC pertenece: {$m['tipo']} (o desmarca «Pertenece a una PC»).");
                $k = 'm' . $m['id'];
                $art = ['mobiliario_id' => $m['id'],
                        'descripcion' => $m['tipo'] . ($m['num_inventario'] ? " {$m['num_inventario']}" : ($pcAfectada ? '' : ' (sin etiqueta)')) . ($pcAfectada && !$m['num_inventario'] ? " de {$pcAfectada['numero']}" : ''),
                        'equipo_afectado_id' => $pcAfectada ? (int)$pcAfectada['id'] : null, 'pc_estado' => $pcEstado];
            } else {
                $e = $inv->equipo((int)($a['equipo_id'] ?? 0));
                if (!$e) error_out('Una de las PCs ya no existe.', 404);
                if ((int)$e['laboratorio_id'] !== $labId) error_out('Hay artículos de otro laboratorio.');
                $parte = in_array($a['parte'] ?? '', PrestamoModelo::PARTES, true) ? $a['parte'] : 'completa';
                $k = 'e' . $e['id'];
                if (isset($vistos[$k]) && ($vistos[$k] === 'completa' || $parte === 'completa' || $vistos[$k] === $parte)) {
                    error_out("{$e['numero']} está repetida en la lista.");
                }
                $art = ['equipo_id' => (int)$e['id'], 'parte' => $parte,
                        'descripcion' => $parte === 'completa' ? "{$e['numero']} (PC completa)" : PARTE_TXT[$parte] . " de {$e['numero']}",
                        'equipo_afectado_id' => (int)$e['id'], 'pc_estado' => $pcEstado];   // una PC o su parte siempre es de esa PC
                $vistos[$k] = $parte;
                $k .= $parte;
            }
            if (isset($vistos[$k])) error_out("{$art['descripcion']} está repetido en la lista.");
            $vistos[$k] = true;
            if (empty($art['nuevo']) && ($c = $pre->conflicto($art))) error_out("{$art['descripcion']} ya está prestado a {$c['solicitante']}.", 409);
            $articulos[] = $art;
        }
        if (!$articulos) error_out('Agrega al menos un artículo.');
        try {
            $id = $pre->crear($datos, $articulos, (int)$u['id']);
            $cambia = (bool)array_filter($articulos, static fn($a) => !empty($a['equipo_afectado_id']) || !empty($a['nuevo']));
        } catch (DomainException $ex) {
            error_out($ex->getMessage(), 409);
        }
        $n = count($articulos);
        respuesta($pre, ['id' => $id, 'cambio_inventario' => $cambia, 'mensaje' => "Préstamo registrado: $n artículo" . ($n === 1 ? '' : 's') . " a {$datos['solicitante']}."]);

    case 'editar':
        admin_escritura();
        $d = entrada();
        $p = $pre->obtener((int)($d['id'] ?? 0));
        if (!$p) error_out('Ese préstamo ya no existe.', 404);
        $datos = leer_datos($d);
        if ($p['devuelto_en'] === null && $datos['devolucion_esperada'] <= $p['salida']) error_out('La fecha de regreso debe ser después de la salida.');
        if ($p['devuelto_en'] !== null) $datos['devolucion_esperada'] = $p['devolucion_esperada'];   // ya devuelto: la fecha no cambia
        $pre->editar($p['id'], $datos);
        respuesta($pre, ['mensaje' => 'Préstamo actualizado.']);

    case 'recibir':
        $u = admin_escritura();
        $d = entrada();
        $p = $pre->obtener((int)($d['id'] ?? 0));
        if (!$p) error_out('Ese préstamo ya no existe.', 404);
        if ($p['devuelto_en'] !== null) error_out('Ese préstamo ya se había recibido.', 409);
        $obs = texto($d['obs'] ?? '', 255) ?: null;
        $estados = [];
        foreach ($p['articulos'] as $a) {
            $est = (string)($d['estados'][$a['id']] ?? 'bueno');
            $estados[$a['id']] = in_array($est, PrestamoModelo::ESTADOS_REGRESO, true) ? $est : 'bueno';
        }
        $pre->recibir($p['id'], $estados, $obs, (int)$u['id']);

        // Lo que regresó con detalles o dañado se refleja en el inventario y queda como pendiente
        // (en la PC a la que pertenece, o en el laboratorio si no es de ninguna).
        $avisos = 0;
        $pend = new PendienteModelo();
        foreach ($p['articulos'] as $a) {
            $est = $estados[$a['id']];
            if ($est === 'bueno') continue;
            $avisos++;
            if ($a['mobiliario_id'] && $mob->obtener($a['mobiliario_id'])) {
                $mob->cambiarEstado($a['mobiliario_id'], $est, (int)$u['id']);
            }
            $repuesta = ($a['pc_estado'] ?? '') === 'ok';   // la PC ya tiene otro en su lugar
            if ($est === 'danado' && !$repuesta && $a['equipo_id'] && $a['parte'] !== 'completa' && $inv->equipo($a['equipo_id'])) {
                $inv->lote([$a['equipo_id']], ['perifericos' => [$a['parte'] => 'danado']], (int)$u['id']);
            }
            $que = $est === 'danado' ? 'Reparar o reemplazar' : 'Revisar';
            $texto = "$que {$a['descripcion']}: regresó " . REGRESO_TXT[$est] . " del préstamo a {$p['solicitante']}" . ($obs ? " — $obs" : '');
            $pcId = $repuesta ? null : ($a['equipo_afectado_id'] ?: $a['equipo_id']);
            if ($pcId && $inv->equipo($pcId)) $pend->crear($pcId, mb_substr($texto, 0, 200), null, (int)$u['id'], null, $a['mobiliario_id']);
            else $pend->crear(null, mb_substr($texto, 0, 200), null, (int)$u['id'], $p['laboratorio_id'], $a['mobiliario_id']);
        }
        $pcs = count(array_filter($p['articulos'], static fn($a) => $a['equipo_afectado_id']));
        respuesta($pre, ['mensaje' => 'Préstamo recibido.' . ($avisos ? ' Lo que regresó con detalles quedó en Pendientes.' : ''), 'cambio_inventario' => $avisos > 0 || $pcs > 0]);

    case 'operativa':
        // Se consiguió otro componente: la PC vuelve a funcionar aunque lo prestado no haya regresado
        admin_escritura();
        $d = entrada();
        $p = $pre->obtener((int)($d['id'] ?? 0));
        if (!$p) error_out('Ese préstamo ya no existe.', 404);
        if ($p['devuelto_en'] !== null) error_out('Ese préstamo ya se recibió.', 409);
        $e = $inv->equipo((int)($d['equipo_id'] ?? 0));
        if (!$e) error_out('Esa PC ya no existe.', 404);
        if (!$pre->operativa($p['id'], $e['id'])) error_out("{$e['numero']} ya estaba operativa.", 409);
        respuesta($pre, ['mensaje' => "{$e['numero']} quedó operativa; sigue marcado lo que tiene prestado hasta que lo recibas.", 'cambio_inventario' => true]);

    case 'marcarPC':
        // Cómo queda la PC mientras tiene algo prestado; se cambia desde la ventana de la PC.
        admin_escritura();
        $d = entrada();
        $e = $inv->equipo((int)($d['equipo_id'] ?? 0));
        if (!$e) error_out('Esa PC ya no existe.', 404);
        $marca = (string)($d['marca'] ?? '');
        if (!in_array($marca, PrestamoModelo::MARCAS, true)) error_out('Estado no válido.');
        if (!$pre->marcarPC($e['id'], $marca)) error_out("{$e['numero']} ya no tiene nada prestado.", 409);
        respuesta($pre, ['equipo' => $inv->equipo($e['id']), 'mensaje' => "{$e['numero']} actualizada."]);

    case 'eliminar':
        admin_escritura();
        $d = entrada();
        $p = $pre->obtener((int)($d['id'] ?? 0));
        if (!$p) error_out('Ese préstamo ya no existe.', 404);
        $pre->eliminar($p['id']);
        respuesta($pre, ['mensaje' => 'Préstamo eliminado.', 'cambio_inventario' => true]);

    default:
        error_out('Acción no válida.', 404);
}
