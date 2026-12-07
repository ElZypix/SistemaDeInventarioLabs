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
        foreach ((array)($d['articulos'] ?? []) as $a) {
            if (!empty($a['mobiliario_id'])) {
                $m = $mob->obtener((int)$a['mobiliario_id']);
                if (!$m) error_out('Uno de los muebles ya no existe.', 404);
                if ($m['laboratorio_id'] !== $labId) error_out('Hay artículos de otro laboratorio.');
                $k = 'm' . $m['id'];
                $art = ['mobiliario_id' => $m['id'], 'descripcion' => $m['tipo'] . ' ' . ($m['num_inventario'] ?? '(sin etiqueta)')];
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
                        'descripcion' => $parte === 'completa' ? "{$e['numero']} (PC completa)" : PARTE_TXT[$parte] . " de {$e['numero']}"];
                $vistos[$k] = $parte;
                $k .= $parte;
            }
            if (isset($vistos[$k])) error_out("{$art['descripcion']} está repetido en la lista.");
            $vistos[$k] = true;
            if ($c = $pre->conflicto($art)) error_out("{$art['descripcion']} ya está prestado a {$c['solicitante']}.", 409);
            $articulos[] = $art;
        }
        if (!$articulos) error_out('Agrega al menos un artículo.');
        try {
            $id = $pre->crear($datos, $articulos, (int)$u['id']);
        } catch (DomainException $ex) {
            error_out($ex->getMessage(), 409);
        }
        $n = count($articulos);
        respuesta($pre, ['id' => $id, 'mensaje' => "Préstamo registrado: $n artículo" . ($n === 1 ? '' : 's') . " a {$datos['solicitante']}."]);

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

        // Lo que regresó con detalles o dañado se refleja en el inventario.
        $avisos = 0;
        $pend = new PendienteModelo();
        foreach ($p['articulos'] as $a) {
            $est = $estados[$a['id']];
            if ($est === 'bueno') continue;
            $avisos++;
            if ($a['mobiliario_id'] && $mob->obtener($a['mobiliario_id'])) {
                $mob->cambiarEstado($a['mobiliario_id'], $est, (int)$u['id']);
            } elseif ($a['equipo_id'] && $inv->equipo($a['equipo_id'])) {
                if ($est === 'danado' && $a['parte'] !== 'completa') {
                    $inv->lote([$a['equipo_id']], ['perifericos' => [$a['parte'] => 'danado']], (int)$u['id']);
                }
                $texto = "Regresó " . REGRESO_TXT[$est] . " del préstamo a {$p['solicitante']}: {$a['descripcion']}" . ($obs ? " — $obs" : '');
                $pend->crear($a['equipo_id'], mb_substr($texto, 0, 255), null, (int)$u['id']);
            }
        }
        respuesta($pre, ['mensaje' => 'Préstamo recibido.' . ($avisos ? ' Lo que regresó con detalles quedó anotado en el inventario.' : ''), 'cambio_inventario' => $avisos > 0]);

    case 'eliminar':
        admin_escritura();
        $d = entrada();
        $p = $pre->obtener((int)($d['id'] ?? 0));
        if (!$p) error_out('Ese préstamo ya no existe.', 404);
        $pre->eliminar($p['id']);
        respuesta($pre, ['mensaje' => 'Préstamo eliminado.']);

    default:
        error_out('Acción no válida.', 404);
}
