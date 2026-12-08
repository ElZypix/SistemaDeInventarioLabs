<?php
// model/php/PrestamoModelo.php — Préstamos de PCs (completas o una parte) y de mobiliario.
// Un préstamo está activo mientras devuelto_en sea NULL; está vencido si además ya pasó devolucion_esperada.

declare(strict_types=1);
require_once __DIR__ . '/../../config/conexionBD.php';

final class PrestamoModelo
{
    public const TIPOS = ['docente', 'administrativo', 'area', 'alumno', 'otro'];
    /** Partes de una PC que se pueden prestar sueltas ('completa' = la PC entera). */
    public const PARTES = ['completa', 'monitor', 'teclado', 'mouse'];
    public const ESTADOS_REGRESO = ['bueno', 'regular', 'danado'];
    /** Cómo queda la PC mientras algo suyo está prestado: rojo = Fuera de servicio, ambar = Detalle menor. */
    public const PC_ESTADOS = ['rojo', 'ambar'];
    /** Cómo puede quedar una PC mientras tiene algo prestado ('ok' = Operativa, con reemplazo). */
    public const MARCAS = ['rojo', 'ambar', 'azul', 'ok'];
    /** Así empieza la descripción que SIGLAB pone en la PC mientras hay algo prestado (para saber que la puso él). */
    public const PREFIJO = 'Prestado';

    private PDO $db;

    public function __construct()
    {
        $this->db = Conexion::obtener();
    }

    /** Préstamos con sus artículos. $soloActivos = solo los no devueltos. */
    public function listar(bool $soloActivos = false, ?int $id = null): array
    {
        $sql = 'SELECT p.*, ue.nombre AS entrego_nombre, ur.nombre AS recibio_nombre
                FROM prestamos p
                LEFT JOIN usuarios ue ON ue.id = p.entrego_por
                LEFT JOIN usuarios ur ON ur.id = p.recibio_por';
        $w = []; $par = [];
        if ($soloActivos) $w[] = 'p.devuelto_en IS NULL';
        if ($id !== null) { $w[] = 'p.id = ?'; $par[] = $id; }
        if ($w) $sql .= ' WHERE ' . implode(' AND ', $w);
        $st = $this->db->prepare($sql . ' ORDER BY (CASE WHEN p.devuelto_en IS NULL THEN 0 ELSE 1 END), p.devolucion_esperada, p.id DESC');
        $st->execute($par);
        $filas = $st->fetchAll();
        if (!$filas) return [];

        $ids = array_map(static fn($p) => (int)$p['id'], $filas);
        $st = $this->db->prepare('SELECT * FROM prestamo_articulos WHERE prestamo_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
        $st->execute($ids);
        $arts = [];
        foreach ($st->fetchAll() as $a) {
            $arts[(int)$a['prestamo_id']][] = [
                'id'             => (int)$a['id'],
                'equipo_id'      => $a['equipo_id'] !== null ? (int)$a['equipo_id'] : null,
                'parte'          => $a['parte'],
                'mobiliario_id'  => $a['mobiliario_id'] !== null ? (int)$a['mobiliario_id'] : null,
                'descripcion'    => $a['descripcion'],
                'estado_regreso' => $a['estado_regreso'],
                'equipo_afectado_id' => $a['equipo_afectado_id'] !== null ? (int)$a['equipo_afectado_id'] : null,
                'pc_estado'      => $a['pc_estado'],
            ];
        }
        return array_map(static fn($p) => [
            'id'                  => (int)$p['id'],
            'laboratorio_id'      => (int)$p['laboratorio_id'],
            'solicitante'         => $p['solicitante'],
            'tipo_solicitante'    => $p['tipo_solicitante'],
            'area'                => $p['area'],
            'contacto'            => $p['contacto'],
            'observaciones'       => $p['observaciones'],
            'salida'              => $p['salida'],
            'devolucion_esperada' => $p['devolucion_esperada'],
            'devuelto_en'         => $p['devuelto_en'],
            'obs_devolucion'      => $p['obs_devolucion'],
            'entrego_por'         => $p['entrego_nombre'],
            'recibio_por'         => $p['recibio_nombre'],
            'articulos'           => $arts[(int)$p['id']] ?? [],
        ], $filas);
    }

    public function obtener(int $id): ?array
    {
        return $this->listar(false, $id)[0] ?? null;
    }

    /** Personas a las que ya se les ha prestado (la última vez), para autocompletar. */
    public function personas(): array
    {
        $filas = $this->db->query('SELECT solicitante, tipo_solicitante, area, contacto, salida FROM prestamos ORDER BY salida DESC, id DESC')->fetchAll();
        $vistos = [];
        foreach ($filas as $f) {
            $k = mb_strtolower(trim($f['solicitante']), 'UTF-8');
            if (isset($vistos[$k])) continue;
            $vistos[$k] = ['nombre' => $f['solicitante'], 'tipo' => $f['tipo_solicitante'], 'area' => $f['area'], 'contacto' => $f['contacto']];
            if (count($vistos) >= 300) break;
        }
        return array_values($vistos);
    }

    /** Áreas ya usadas, para autocompletar. */
    public function areas(): array
    {
        return $this->db->query("SELECT DISTINCT area FROM prestamos WHERE area IS NOT NULL AND area <> '' ORDER BY area")->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Qué artículo choca con uno que ya está prestado (o null si está libre).
     * Una PC completa choca con cualquier parte de esa PC y al revés.
     */
    public function conflicto(array $art, int $exceptoPrestamo = 0): ?array
    {
        if (!empty($art['mobiliario_id'])) {
            $st = $this->db->prepare('SELECT a.descripcion, p.solicitante FROM prestamo_articulos a JOIN prestamos p ON p.id = a.prestamo_id
                                      WHERE p.devuelto_en IS NULL AND a.mobiliario_id = ? AND p.id <> ?');
            $st->execute([(int)$art['mobiliario_id'], $exceptoPrestamo]);
        } else {
            $st = $this->db->prepare("SELECT a.descripcion, p.solicitante FROM prestamo_articulos a JOIN prestamos p ON p.id = a.prestamo_id
                                      WHERE p.devuelto_en IS NULL AND a.equipo_id = ? AND p.id <> ?
                                        AND (a.parte = 'completa' OR ? = 'completa' OR a.parte = ?)");
            $st->execute([(int)$art['equipo_id'], $exceptoPrestamo, $art['parte'], $art['parte']]);
        }
        return $st->fetch() ?: null;
    }

    /** Crea el préstamo. $d y $articulos ya vienen validados. */
    public function crear(array $d, array $articulos, int $usuarioId): int
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO prestamos (laboratorio_id, solicitante, tipo_solicitante, area, contacto, observaciones, salida, devolucion_esperada, entrego_por)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                     ->execute([$d['laboratorio_id'], $d['solicitante'], $d['tipo_solicitante'], $d['area'], $d['contacto'], $d['observaciones'],
                                $d['salida'], $d['devolucion_esperada'], $usuarioId]);
            $id = (int)$this->db->lastInsertId();
            if ($id === 0) $id = (int)$this->db->query('SELECT MAX(id) FROM prestamos')->fetchColumn();
            $ins = $this->db->prepare('INSERT INTO prestamo_articulos (prestamo_id, equipo_id, parte, mobiliario_id, descripcion, equipo_afectado_id, pc_estado, estado_previo, motivo_previo)
                                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $afectadas = [];
            foreach ($articulos as $a) {
                // Artículo nuevo ("Otro…"): se da de alta en el inventario (Mobiliario y accesorios).
                if (!empty($a['nuevo'])) {
                    $a['mobiliario_id'] = $this->altaArticulo((int)$d['laboratorio_id'], $a['nuevo'], $a['equipo_afectado_id'] ?? null, $usuarioId);
                }
                // Se revisa otra vez dentro de la transacción por si alguien lo prestó al mismo tiempo.
                if (empty($a['nuevo']) && ($c = $this->conflicto($a))) throw new DomainException("{$a['descripcion']} ya está prestado a {$c['solicitante']}.");
                $eqAf = $a['equipo_afectado_id'] ?? null;
                [$prev, $motPrev] = $eqAf ? $this->estadoOriginal((int)$eqAf) : [null, null];
                $ins->execute([$id, $a['equipo_id'] ?? null, $a['parte'] ?? null, $a['mobiliario_id'] ?? null, $a['descripcion'],
                               $eqAf, $eqAf ? ($a['pc_estado'] ?? 'rojo') : null, $prev, $motPrev]);
                if ($eqAf) $afectadas[(int)$eqAf] = true;
            }
            foreach (array_keys($afectadas) as $eq) $this->pintarPC($eq);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Cambia los datos del préstamo (quién, área, observaciones, fecha de regreso). */
    public function editar(int $id, array $d): void
    {
        $this->db->prepare('UPDATE prestamos SET solicitante = ?, tipo_solicitante = ?, area = ?, contacto = ?, observaciones = ?, devolucion_esperada = ? WHERE id = ?')
                 ->execute([$d['solicitante'], $d['tipo_solicitante'], $d['area'], $d['contacto'], $d['observaciones'], $d['devolucion_esperada'], $id]);
    }

    /**
     * Marca el préstamo como devuelto.
     * @param array<int,string> $estados  id del artículo => bueno|regular|danado
     */
    public function recibir(int $id, array $estados, ?string $obs, int $usuarioId): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE prestamos SET devuelto_en = ?, recibio_por = ?, obs_devolucion = ? WHERE id = ? AND devuelto_en IS NULL')
                     ->execute([date('Y-m-d H:i:s'), $usuarioId, $obs, $id]);
            $up = $this->db->prepare('UPDATE prestamo_articulos SET estado_regreso = ? WHERE id = ? AND prestamo_id = ?');
            foreach ($estados as $artId => $est) $up->execute([$est, (int)$artId, $id]);
            $this->liberarPCs(['id' => $id], $estados);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Da de alta un artículo nuevo (p. ej. "Cable HDMI") y lo liga a la PC si pertenece a una. */
    private function altaArticulo(int $labId, array $n, ?int $equipoId, int $usuarioId): int
    {
        $this->db->prepare('INSERT INTO mobiliario (laboratorio_id, tipo, num_inventario, descripcion, estado, actualizado_en, actualizado_por) VALUES (?, ?, ?, ?, ?, ?, ?)')
                 ->execute([$labId, $n['tipo'], $n['num_inventario'] ?? null, $n['descripcion'] ?? null, 'bueno', date('Y-m-d H:i:s'), $usuarioId]);
        $mid = (int)$this->db->lastInsertId() ?: (int)$this->db->query('SELECT MAX(id) FROM mobiliario')->fetchColumn();
        if ($equipoId) {
            $this->db->prepare('INSERT INTO mobiliario_equipo (mobiliario_id, equipo_id) VALUES (?, ?)')->execute([$mid, $equipoId]);
        }
        return $mid;
    }

    /** Artículos prestados ahora mismo que afectan a la PC. */
    private function activosDePC(int $equipoId, int $exceptoPrestamo = 0): array
    {
        $st = $this->db->prepare("SELECT a.*, p.solicitante FROM prestamo_articulos a JOIN prestamos p ON p.id = a.prestamo_id
                                  WHERE a.equipo_afectado_id = ? AND p.devuelto_en IS NULL AND p.id <> ?
                                    AND a.pc_estado IN ('rojo', 'ambar', 'azul', 'ok') ORDER BY a.id");
        $st->execute([$equipoId, $exceptoPrestamo]);
        return $st->fetchAll();
    }

    /** Estado que tenía la PC antes de cualquier préstamo (si ya estaba afectada, el que se guardó entonces). */
    private function estadoOriginal(int $equipoId): array
    {
        $ya = $this->activosDePC($equipoId);
        if ($ya) return [$ya[0]['estado_previo'], $ya[0]['motivo_previo']];
        $st = $this->db->prepare('SELECT estado_manual, motivo_manual FROM equipos WHERE id = ?');
        $st->execute([$equipoId]);
        $e = $st->fetch() ?: ['estado_manual' => null, 'motivo_manual' => null];
        return [$e['estado_manual'] ?: null, $e['motivo_manual'] ?: null];
    }

    private function fijarEstadoPC(int $equipoId, ?string $estado, ?string $motivo): void
    {
        $this->db->prepare('UPDATE equipos SET estado_manual = ?, motivo_manual = ? WHERE id = ?')
                 ->execute([$estado, $motivo !== null ? mb_substr($motivo, 0, 200) : null, $equipoId]);
    }

    /** Pone la PC según lo que tiene prestado: "Prestado a Ana: Cable HDMI · Monitor". */
    private function pintarPC(int $equipoId): void
    {
        $arts = $this->activosDePC($equipoId);
        if (!$arts) return;
        // La peor marca de lo prestado; si todo ya tiene reemplazo ('ok'), la PC queda Operativa pero sigue indicando el préstamo.
        $marcas = array_column($arts, 'pc_estado');
        $estado = 'verde';
        foreach (['rojo', 'ambar', 'azul'] as $m) if (in_array($m, $marcas, true)) { $estado = $m; break; }
        $porPersona = [];
        foreach ($arts as $a) {
            $porPersona[$a['solicitante']][] = preg_replace('/ de PC\S+$| \(PC completa\)$/', '', $a['descripcion'])
                . ($a['pc_estado'] === 'ok' ? ' (con reemplazo)' : '');
        }
        $partes = [];
        foreach ($porPersona as $quien => $cosas) $partes[] = "a $quien: " . implode(', ', array_unique($cosas));
        $this->fijarEstadoPC($equipoId, $estado, self::PREFIJO . ' ' . implode(' · ', $partes));
    }

    /**
     * Después de recibir o eliminar un préstamo: cada PC que afectaba queda según lo que regresó
     * (bueno → su estado anterior; regular → Detalle menor; dañado → Fuera de servicio),
     * a menos que todavía tenga otras cosas prestadas.
     * @param array $p  préstamo (antes de borrarlo, si se elimina)
     * @param array<int,string> $estados  id de artículo => estado de regreso (vacío = como si regresara bien)
     */
    public function liberarPCs(array $p, array $estados = []): void
    {
        $porPC = [];
        $st = $this->db->prepare("SELECT * FROM prestamo_articulos WHERE prestamo_id = ? AND equipo_afectado_id IS NOT NULL
                                  AND pc_estado IN ('rojo', 'ambar', 'azul', 'ok')");
        $st->execute([$p['id']]);
        foreach ($st->fetchAll() as $a) $porPC[(int)$a['equipo_afectado_id']][] = $a;
        foreach ($porPC as $eq => $arts) {
            if ($this->activosDePC($eq, (int)$p['id'])) { $this->pintarPC($eq); continue; }
            $peor = 'bueno';
            $nombres = [];
            foreach ($arts as $a) {
                // Lo que ya tenía reemplazo no cambia la PC aunque regrese mal (el pendiente va al laboratorio).
                $e = $a['pc_estado'] === 'ok' ? 'bueno' : ($estados[(int)$a['id']] ?? 'bueno');
                if ($e === 'danado' || ($e === 'regular' && $peor === 'bueno')) $peor = $e;
                if ($e !== 'bueno') $nombres[] = preg_replace('/ de PC\S+$| \(PC completa\)$/', '', $a['descripcion']);
            }
            if ($peor === 'danado') {
                $this->fijarEstadoPC($eq, 'rojo', 'Regresó dañado del préstamo: ' . implode(', ', $nombres));
            } elseif ($peor === 'regular') {
                $this->fijarEstadoPC($eq, 'ambar', 'Regresó con detalles del préstamo: ' . implode(', ', $nombres));
            } else {
                // Regresa a como estaba, solo si nadie cambió el estado mientras tanto.
                $q = $this->db->prepare('SELECT motivo_manual FROM equipos WHERE id = ?');
                $q->execute([$eq]);
                if (str_starts_with((string)$q->fetchColumn(), self::PREFIJO)) {
                    $this->fijarEstadoPC($eq, $arts[0]['estado_previo'] ?: null, $arts[0]['motivo_previo'] ?: null);
                }
            }
        }
    }

    /**
     * PCs que tienen algo prestado y por eso no se pueden editar fuera de Préstamos.
     * @return array<int,array{solicitante:string,partes:string[]}>  equipo_id => quién y qué partes
     */
    public function bloqueos(): array
    {
        $out = [];
        // También las que ya están operativas con un reemplazo: su estado sigue diciendo qué tienen prestado.
        $q = $this->db->query("SELECT a.equipo_afectado_id AS eq, a.parte, a.pc_estado, p.solicitante FROM prestamo_articulos a
                               JOIN prestamos p ON p.id = a.prestamo_id
                               WHERE p.devuelto_en IS NULL AND a.equipo_afectado_id IS NOT NULL AND a.pc_estado IN ('rojo', 'ambar', 'azul', 'ok')");
        foreach ($q->fetchAll() as $r) {
            $id = (int)$r['eq'];
            $out[$id]['solicitante'] = $r['solicitante'];
            $out[$id]['partes'] ??= [];
            // PC completa: todos sus periféricos quedan bloqueados
            // Lo que ya tiene reemplazo sí se puede editar (es otro monitor, otro mouse…)
            $partes = $r['pc_estado'] === 'ok' ? [] : ($r['parte'] === 'completa' ? ['monitor', 'teclado', 'mouse', 'cpu'] : ($r['parte'] ? [$r['parte']] : []));
            $out[$id]['partes'] = array_values(array_unique([...$out[$id]['partes'], ...$partes]));
        }
        return $out;
    }

    /**
     * Encontraron con qué reponer lo prestado: la PC queda Operativa ("Prestado a X: Cable HDMI (con reemplazo)")
     * aunque el préstamo siga activo. Al recibirlo vuelve a su estado de antes.
     */
    public function operativa(int $prestamoId, int $equipoId): bool
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("SELECT * FROM prestamo_articulos WHERE prestamo_id = ? AND equipo_afectado_id = ?
                                      AND pc_estado IN ('rojo', 'ambar', 'azul') ORDER BY id");
            $st->execute([$prestamoId, $equipoId]);
            $arts = $st->fetchAll();
            if (!$arts) { $this->db->rollBack(); return false; }
            $this->db->prepare("UPDATE prestamo_articulos SET pc_estado = 'ok' WHERE prestamo_id = ? AND equipo_afectado_id = ?
                                AND pc_estado IN ('rojo', 'ambar', 'azul')")->execute([$prestamoId, $equipoId]);
            // Queda Operativa, pero sigue diciendo qué tiene prestado y a quién.
            $this->pintarPC($equipoId);
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Cambia cómo está la PC mientras tiene algo prestado (Operativa, Detalle menor, Fuera de servicio, En revisión).
     * La descripción ("Prestado a X: …") se sigue escribiendo sola.
     */
    public function marcarPC(int $equipoId, string $marca): bool
    {
        if (!in_array($marca, self::MARCAS, true)) return false;
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("UPDATE prestamo_articulos SET pc_estado = ? WHERE equipo_afectado_id = ?
                                      AND pc_estado IN ('rojo', 'ambar', 'azul', 'ok')
                                      AND prestamo_id IN (SELECT id FROM prestamos WHERE devuelto_en IS NULL)");
            $st->execute([$marca, $equipoId]);
            if (!$this->activosDePC($equipoId)) { $this->db->rollBack(); return false; }
            $this->pintarPC($equipoId);
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Borra un préstamo registrado por error. Si seguía activo, las PCs regresan a su estado anterior. */
    public function eliminar(int $id): void
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT devuelto_en FROM prestamos WHERE id = ?');
            $st->execute([$id]);
            $activo = $st->fetchColumn() === null;
            if ($activo) $this->liberarPCs(['id' => $id]);
            $this->db->prepare('DELETE FROM prestamos WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
