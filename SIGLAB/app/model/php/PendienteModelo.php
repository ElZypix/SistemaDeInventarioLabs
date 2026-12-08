<?php
// model/php/PendienteModelo.php — Pendientes (tareas) por equipo.

declare(strict_types=1);
require_once __DIR__ . '/../../config/conexionBD.php';

final class PendienteModelo
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Conexion::obtener();
    }

    /** Lista pendientes; $labId = null para todos los laboratorios. */
    public function listar(?int $labId = null, bool $conHechos = true): array
    {
        // Un pendiente puede ser de una PC, de un artículo (cable, silla…) o solo del laboratorio.
        $sql = 'SELECT p.*, e.numero, COALESCE(e.laboratorio_id, m.laboratorio_id, p.laboratorio_id) AS lab_id,
                       m.tipo AS mob_tipo, m.num_inventario AS mob_num, u.nombre AS creado_por_nombre
                FROM pendientes p
                LEFT JOIN equipos e ON e.id = p.equipo_id
                LEFT JOIN mobiliario m ON m.id = p.mobiliario_id
                LEFT JOIN usuarios u ON u.id = p.creado_por
                WHERE (p.equipo_id IS NOT NULL OR p.laboratorio_id IS NOT NULL OR p.mobiliario_id IS NOT NULL)';
        $par = [];
        if ($labId !== null) { $sql .= ' AND COALESCE(e.laboratorio_id, m.laboratorio_id, p.laboratorio_id) = ?'; $par[] = $labId; }
        if (!$conHechos) $sql .= ' AND p.hecho = 0';
        $st = $this->db->prepare($sql . ' ORDER BY p.hecho, p.creado_en DESC');
        $st->execute($par);
        return array_map(static fn($r) => [
            'id'             => (int)$r['id'],
            'equipo_id'      => $r['equipo_id'] !== null ? (int)$r['equipo_id'] : null,
            'numero'         => $r['numero'],
            'laboratorio_id' => (int)$r['lab_id'],
            'mobiliario_id'  => $r['mobiliario_id'] !== null ? (int)$r['mobiliario_id'] : null,
            'articulo'       => $r['mob_tipo'] !== null ? trim($r['mob_tipo'] . ' ' . ($r['mob_num'] ?? '')) : null,
            'texto'          => $r['texto'],
            'responsable'    => $r['responsable'],
            'hecho'          => (int)$r['hecho'] === 1,
            'creado_en'      => $r['creado_en'],
            'creado_por'     => $r['creado_por_nombre'],
            'hecho_en'       => $r['hecho_en'],
        ], $st->fetchAll());
    }

    public function porEquipo(int $equipoId): array
    {
        return array_values(array_filter($this->listar(null), static fn($p) => $p['equipo_id'] === $equipoId));
    }

    public function porLaboratorio(int $labId): array
    {
        return $this->listar($labId);
    }

    public function obtener(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM pendientes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** $equipoId = null para un pendiente sin PC: entonces va ligado al laboratorio y, si aplica, a un artículo. */
    public function crear(?int $equipoId, string $texto, ?string $responsable, int $usuarioId, ?int $labId = null, ?int $mobId = null): int
    {
        $this->db->prepare('INSERT INTO pendientes (equipo_id, laboratorio_id, mobiliario_id, texto, responsable, hecho, creado_en, creado_por) VALUES (?, ?, ?, ?, ?, 0, ?, ?)')
                 ->execute([$equipoId, $equipoId ? null : $labId, $mobId, $texto, $responsable, date('Y-m-d H:i:s'), $usuarioId]);
        $id = (int)$this->db->lastInsertId();
        return $id ?: (int)$this->db->query('SELECT MAX(id) FROM pendientes')->fetchColumn();
    }

    public function marcar(int $id, bool $hecho): void
    {
        $this->db->prepare('UPDATE pendientes SET hecho = ?, hecho_en = ? WHERE id = ?')
                 ->execute([$hecho ? 1 : 0, $hecho ? date('Y-m-d H:i:s') : null, $id]);
    }

    public function eliminar(int $id): void
    {
        $this->db->prepare('DELETE FROM pendientes WHERE id = ?')->execute([$id]);
    }
}
