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
            $ins = $this->db->prepare('INSERT INTO prestamo_articulos (prestamo_id, equipo_id, parte, mobiliario_id, descripcion) VALUES (?, ?, ?, ?, ?)');
            foreach ($articulos as $a) {
                // Se revisa otra vez dentro de la transacción por si alguien lo prestó al mismo tiempo.
                if ($c = $this->conflicto($a)) throw new DomainException("{$a['descripcion']} ya está prestado a {$c['solicitante']}.");
                $ins->execute([$id, $a['equipo_id'] ?? null, $a['parte'] ?? null, $a['mobiliario_id'] ?? null, $a['descripcion']]);
            }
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
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function eliminar(int $id): void
    {
        $this->db->prepare('DELETE FROM prestamos WHERE id = ?')->execute([$id]);
    }
}
