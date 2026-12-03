<?php
// ctrl/php/mobiliarioApi.php — Mobiliario de los laboratorios y su relación con las PCs.

declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../model/php/MobiliarioModelo.php';
require_once __DIR__ . '/../../model/php/InventarioModelo.php';

$accion = $_GET['accion'] ?? '';
$mob = new MobiliarioModelo();
$inv = new InventarioModelo();

/** Respuesta común: la lista completa (es corta) y los tipos para el combobox. */
function respuesta(MobiliarioModelo $mob, array $extra = []): never
{
    json_out(['ok' => true, 'mobiliario' => $mob->listar(), 'tipos' => $mob->tipos()] + $extra);
}

/** Tipo escrito por el usuario (obligatorio). */
function leer_tipo(array $d, MobiliarioModelo $mob): string
{
    $tipo = texto($d['tipo'] ?? '', 60);
    if ($tipo === '') error_out('Elige el tipo (silla, mesa, escritorio…).');
    return $mob->normalizarTipo($tipo);
}

/** Número de etiqueta (opcional, sin formato fijo por ahora). */
function leer_numero(array $d): ?string
{
    $n = preg_replace('/\s+/', ' ', texto($d['num_inventario'] ?? '', 60));
    return $n === '' ? null : $n;
}

/** Ids de PCs que existen y son del laboratorio indicado. */
function equipos_validos(array $ids, int $labId, InventarioModelo $inv): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $ok = [];
    foreach ($inv->equipos($labId, $ids) as $e) $ok[] = (int)$e['id'];
    if (count($ok) !== count($ids)) error_out('Alguna de las PCs elegidas ya no existe o es de otro laboratorio.');
    return $ok;
}

switch ($accion) {

    case 'listar':
        usuario_actual();
        respuesta($mob);

    case 'guardar':
        $u = admin_escritura();
        $d = entrada();
        $id = (int)($d['id'] ?? 0);
        if ($id && !$mob->obtener($id)) error_out('Ese mueble ya no existe.', 404);
        $labId = (int)($d['laboratorio_id'] ?? 0);
        if (!$inv->laboratorio($labId)) error_out('Elige un laboratorio válido.');
        $tipo = leer_tipo($d, $mob);
        $num = leer_numero($d);
        if ($num !== null && $mob->existeNumero($num, $id)) error_out("Ya hay un mueble con el número $num.", 409);
        $estado = in_array($d['estado'] ?? '', MobiliarioModelo::ESTADOS, true) ? $d['estado'] : 'bueno';
        $datos = [
            'id' => $id ?: null, 'laboratorio_id' => $labId, 'tipo' => $tipo, 'num_inventario' => $num,
            'descripcion' => texto($d['descripcion'] ?? '', 160) ?: null,
            'estado' => $estado,
            'ubicacion' => texto($d['ubicacion'] ?? '', 80) ?: null,
            'observaciones' => texto($d['observaciones'] ?? '', 255) ?: null,
        ];
        if (array_key_exists('equipos', $d)) {
            $eqs = equipos_validos((array)$d['equipos'], $labId, $inv);
            if (MobiliarioModelo::exclusivo($tipo) && count($eqs) > 1) error_out('Una silla solo puede estar en una PC.');
            $datos['equipos'] = $eqs;
        }
        $nuevoId = $mob->guardar($datos, (int)$u['id']);
        respuesta($mob, ['id' => $nuevoId, 'mensaje' => $id ? 'Cambios guardados.' : 'Registro agregado.']);

    case 'agregarVarios':
        // Alta rápida: un número de etiqueta por renglón (o solo una cantidad, sin números).
        $u = admin_escritura();
        $d = entrada();
        $labId = (int)($d['laboratorio_id'] ?? 0);
        if (!$inv->laboratorio($labId)) error_out('Elige un laboratorio válido.');
        $tipo = leer_tipo($d, $mob);
        $estado = in_array($d['estado'] ?? '', MobiliarioModelo::ESTADOS, true) ? $d['estado'] : 'bueno';
        $nums = array_values(array_filter(array_map(static fn($x) => texto($x, 60), (array)($d['numeros'] ?? [])), 'strlen'));
        $cantidad = (int)($d['cantidad'] ?? 0);
        if (!$nums && ($cantidad < 1 || $cantidad > 200)) error_out('Escribe los números de etiqueta o una cantidad entre 1 y 200.');
        $vistos = [];
        foreach ($nums as $n) {
            $k = mb_strtolower($n, 'UTF-8');
            if (isset($vistos[$k])) error_out("El número $n está repetido en la lista.");
            if ($mob->existeNumero($n)) error_out("El número $n ya está registrado.", 409);
            $vistos[$k] = true;
        }
        $lista = $nums ?: array_fill(0, $cantidad, null);
        foreach ($lista as $n) {
            $mob->guardar(['laboratorio_id' => $labId, 'tipo' => $tipo, 'num_inventario' => $n, 'descripcion' => texto($d['descripcion'] ?? '', 160) ?: null,
                           'estado' => $estado, 'ubicacion' => texto($d['ubicacion'] ?? '', 80) ?: null, 'observaciones' => null], (int)$u['id']);
        }
        $n = count($lista);
        respuesta($mob, ['mensaje' => ($n === 1 ? 'Se agregó 1 registro' : "Se agregaron $n registros") . " de $tipo."]);

    case 'asignar':
        // Desde la ficha de la PC: qué silla / mesa tiene.
        $u = admin_escritura();
        $d = entrada();
        $e = $inv->equipo((int)($d['equipo_id'] ?? 0));
        if (!$e) error_out('La PC ya no existe.', 404);
        $tipo = leer_tipo($d, $mob);
        $mobId = isset($d['mobiliario_id']) && $d['mobiliario_id'] !== null && $d['mobiliario_id'] !== '' ? (int)$d['mobiliario_id'] : null;
        if ($mobId !== null) {
            $m = $mob->obtener($mobId);
            if (!$m) error_out('Ese mueble ya no existe.', 404);
            if ($m['laboratorio_id'] !== (int)$e['laboratorio_id']) error_out('Ese mueble es de otro laboratorio.');
            if (mb_strtolower($m['tipo'], 'UTF-8') !== mb_strtolower($tipo, 'UTF-8')) error_out('El mueble elegido no es de ese tipo.');
            $tipo = $m['tipo'];
        }
        $tocadas = $mob->asignar((int)$e['id'], $tipo, $mobId, (bool)($d['intercambiar'] ?? false), (int)$u['id']);
        respuesta($mob, ['equipos' => $tocadas]);

    case 'crearYAsignar':
        // Desde la ficha: "Nueva silla" con su número, ya puesta en esta PC.
        $u = admin_escritura();
        $d = entrada();
        $e = $inv->equipo((int)($d['equipo_id'] ?? 0));
        if (!$e) error_out('La PC ya no existe.', 404);
        $tipo = leer_tipo($d, $mob);
        $num = leer_numero($d);
        if ($num !== null) {
            $ya = $mob->porNumero($num);
            if ($ya) error_out("El número $num ya está registrado ({$ya['tipo']}). Elígelo de la lista.", 409);
        }
        $id = $mob->guardar(['laboratorio_id' => (int)$e['laboratorio_id'], 'tipo' => $tipo, 'num_inventario' => $num,
                             'descripcion' => null, 'estado' => 'bueno', 'ubicacion' => null, 'observaciones' => null], (int)$u['id']);
        $mob->asignar((int)$e['id'], $tipo, $id, false, (int)$u['id']);
        respuesta($mob, ['id' => $id, 'mensaje' => "Se agregó $tipo" . ($num ? " $num" : '') . " a {$e['numero']}."]);

    case 'estado':
        $u = admin_escritura();
        $d = entrada();
        $m = $mob->obtener((int)($d['id'] ?? 0));
        if (!$m) error_out('Ese mueble ya no existe.', 404);
        $estado = $d['estado'] ?? '';
        if (!in_array($estado, MobiliarioModelo::ESTADOS, true)) error_out('Estado no válido.');
        $mob->cambiarEstado($m['id'], $estado, (int)$u['id']);
        respuesta($mob);

    case 'captura':
        // Captura rápida por PC: [{equipo_id, num}]
        $u = admin_escritura();
        $d = entrada();
        $labId = (int)($d['laboratorio_id'] ?? 0);
        if (!$inv->laboratorio($labId)) error_out('Elige un laboratorio válido.');
        $tipo = leer_tipo($d, $mob);
        $porEquipo = [];
        $vistos = [];
        foreach ((array)($d['filas'] ?? []) as $f) {
            $num = preg_replace('/\s+/', ' ', texto($f['num'] ?? '', 60));
            if ($num === '') continue;
            $porEquipo[(int)($f['equipo_id'] ?? 0)] = $num;
            $k = mb_strtolower($num, 'UTF-8');
            if (MobiliarioModelo::exclusivo($tipo) && isset($vistos[$k])) error_out("El número $num está en dos PCs; una silla solo puede estar en una.");
            $vistos[$k] = true;
        }
        if (!$porEquipo) error_out('Escribe al menos un número.');
        equipos_validos(array_keys($porEquipo), $labId, $inv);
        try {
            $r = $mob->capturaPorEquipo($labId, $tipo, $porEquipo, (int)$u['id']);
        } catch (DomainException $ex) {
            error_out($ex->getMessage(), 409);
        }
        respuesta($mob, ['mensaje' => "Listo: {$r['ligados']} PC" . ($r['ligados'] === 1 ? '' : 's') . " con $tipo" . ($r['creados'] ? " ({$r['creados']} nueva" . ($r['creados'] === 1 ? '' : 's') . ')' : '') . '.']);

    case 'generar':
        // Una silla para cada PC y una mesa por cada N PCs juntas de la misma fila (sin etiqueta).
        $u = admin_escritura();
        $d = entrada();
        $labs = ($d['laboratorio_id'] ?? '') === 'todos' ? array_column($inv->laboratorios(), 'id') : [(int)($d['laboratorio_id'] ?? 0)];
        foreach ($labs as $l) if (!$inv->laboratorio((int)$l)) error_out('Elige un laboratorio válido.');
        $sillas = (bool)($d['sillas'] ?? true);
        $mesas = (bool)($d['mesas'] ?? true);
        $porMesa = max(1, min(10, (int)($d['por_mesa'] ?? 2)));
        if (!$sillas && !$mesas) error_out('Elige sillas, mesas o las dos.');
        $t = ['sillas' => 0, 'mesas' => 0];
        foreach ($labs as $l) {
            $r = $mob->generarPorPC((int)$l, $sillas, $mesas, $porMesa, (int)$u['id']);
            $t['sillas'] += $r['sillas']; $t['mesas'] += $r['mesas'];
        }
        $partes = [];
        if ($sillas) $partes[] = $t['sillas'] === 1 ? '1 silla' : "{$t['sillas']} sillas";
        if ($mesas) $partes[] = $t['mesas'] === 1 ? '1 mesa' : "{$t['mesas']} mesas";
        respuesta($mob, ['mensaje' => ($t['sillas'] + $t['mesas'] ? 'Se registraron ' . implode(' y ', $partes) . ' sin etiqueta.' : 'Todas las PCs ya tenían silla y mesa.')]);

    case 'eliminar':
        admin_escritura();
        $d = entrada();
        $m = $mob->obtener((int)($d['id'] ?? 0));
        if (!$m) error_out('Ese mueble ya no existe.', 404);
        $mob->eliminar($m['id']);
        respuesta($mob, ['mensaje' => 'Registro eliminado.']);

    default:
        error_out('Acción no válida.', 404);
}
