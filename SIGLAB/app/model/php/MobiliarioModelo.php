<?php
// model/php/MobiliarioModelo.php — Mobiliario y equipo de apoyo de cada laboratorio.
// Cada mueble puede ligarse a PCs: una silla a UNA sola PC; una mesa (o lo que sea) a varias.
// Una PC tiene como máximo un mueble de cada tipo (una silla, una mesa...).

declare(strict_types=1);
require_once __DIR__ . '/../../config/conexionBD.php';

final class MobiliarioModelo
{
    public const ESTADOS = ['bueno', 'regular', 'danado'];
    /** Tipos sugeridos (se pueden agregar otros con "Otro…"). */
    public const TIPOS_BASE = ['Silla', 'Mesa', 'Escritorio', 'Pizarrón', 'Aire acondicionado', 'Proyector', 'Pantalla de proyección', 'Bote de basura',
                               'Cable HDMI', 'Cable Ethernet', 'Cable VGA', 'Cable de corriente', 'Extensión', 'Adaptador', 'Control remoto'];
    /** Tipos que solo pueden estar en una PC a la vez. */
    public const EXCLUSIVOS = ['silla'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Conexion::obtener();
    }

    public static function exclusivo(string $tipo): bool
    {
        return in_array(mb_strtolower($tipo, 'UTF-8'), self::EXCLUSIVOS, true);
    }

    /** Todo el mobiliario con las PCs a las que está ligado. */
    public function listar(?array $ids = null): array
    {
        $sql = 'SELECT m.*, u.nombre AS actualizado_por_nombre FROM mobiliario m LEFT JOIN usuarios u ON u.id = m.actualizado_por';
        $par = [];
        if ($ids !== null) {
            if (!$ids) return [];
            $sql .= ' WHERE m.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $par = array_values($ids);
        }
        $st = $this->db->prepare($sql . ' ORDER BY m.laboratorio_id, m.tipo, m.num_inventario, m.id');
        $st->execute($par);
        $filas = $st->fetchAll();

        $rel = [];
        foreach ($this->db->query('SELECT mobiliario_id, equipo_id FROM mobiliario_equipo ORDER BY equipo_id') as $r) {
            $rel[(int)$r['mobiliario_id']][] = (int)$r['equipo_id'];
        }
        return array_map(static fn($m) => [
            'id'             => (int)$m['id'],
            'laboratorio_id' => (int)$m['laboratorio_id'],
            'tipo'           => $m['tipo'],
            'num_inventario' => $m['num_inventario'],
            'descripcion'    => $m['descripcion'],
            'estado'         => $m['estado'],
            'ubicacion'      => $m['ubicacion'],
            'observaciones'  => $m['observaciones'],
            'equipos'        => $rel[(int)$m['id']] ?? [],
            'actualizado_en' => $m['actualizado_en'],
            'actualizado_por' => $m['actualizado_por_nombre'],
        ], $filas);
    }

    public function obtener(int $id): ?array
    {
        return $this->listar([$id])[0] ?? null;
    }

    /** Tipos para el combobox: los sugeridos + los que ya se usan. */
    public function tipos(): array
    {
        $usados = $this->db->query('SELECT DISTINCT tipo FROM mobiliario')->fetchAll(PDO::FETCH_COLUMN);
        $todos = self::TIPOS_BASE;
        foreach ($usados as $t) {
            $ya = false;
            foreach ($todos as $x) if (mb_strtolower($x, 'UTF-8') === mb_strtolower($t, 'UTF-8')) $ya = true;
            if (!$ya) $todos[] = $t;
        }
        return $todos;
    }

    /** Devuelve el tipo escrito tal como ya existe (para no tener "silla" y "Silla"). */
    public function normalizarTipo(string $tipo): string
    {
        foreach ($this->tipos() as $t) {
            if (mb_strtolower($t, 'UTF-8') === mb_strtolower($tipo, 'UTF-8')) return $t;
        }
        return mb_strtoupper(mb_substr($tipo, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($tipo, 1, null, 'UTF-8');
    }

    public function porNumero(string $num): ?array
    {
        $st = $this->db->prepare('SELECT id FROM mobiliario WHERE LOWER(num_inventario) = LOWER(?)');
        $st->execute([$num]);
        $id = $st->fetchColumn();
        return $id ? $this->obtener((int)$id) : null;
    }

    public function existeNumero(string $num, int $exceptoId = 0): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM mobiliario WHERE LOWER(num_inventario) = LOWER(?) AND id <> ?');
        $st->execute([$num, $exceptoId]);
        return (int)$st->fetchColumn() > 0;
    }

    /** Crea o actualiza un mueble. $d ya viene validado. Devuelve el id. */
    public function guardar(array $d, int $usuarioId): int
    {
        $ahora = date('Y-m-d H:i:s');
        $vals = [$d['laboratorio_id'], $d['tipo'], $d['num_inventario'], $d['descripcion'], $d['estado'], $d['ubicacion'], $d['observaciones'], $ahora, $usuarioId];
        $this->db->beginTransaction();
        try {
            if (!empty($d['id'])) {
                $id = (int)$d['id'];
                $this->db->prepare('UPDATE mobiliario SET laboratorio_id = ?, tipo = ?, num_inventario = ?, descripcion = ?, estado = ?, ubicacion = ?,
                                    observaciones = ?, actualizado_en = ?, actualizado_por = ? WHERE id = ?')
                         ->execute([...$vals, $id]);
            } else {
                $this->db->prepare('INSERT INTO mobiliario (laboratorio_id, tipo, num_inventario, descripcion, estado, ubicacion, observaciones, actualizado_en, actualizado_por)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute($vals);
                $id = (int)$this->db->lastInsertId();
                if ($id === 0) $id = (int)$this->db->query('SELECT MAX(id) FROM mobiliario')->fetchColumn();
            }
            if (array_key_exists('equipos', $d)) $this->ligar($id, $d['tipo'], $d['equipos']);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Deja el mueble ligado exactamente a esas PCs. A cada PC se le quita el mueble del mismo tipo
     * que tuviera antes (una PC no puede tener dos sillas ni dos mesas).
     */
    private function ligar(int $id, string $tipo, array $equipos): void
    {
        $equipos = array_values(array_unique(array_map('intval', $equipos)));
        if (self::exclusivo($tipo)) $equipos = array_slice($equipos, 0, 1);
        $this->db->prepare('DELETE FROM mobiliario_equipo WHERE mobiliario_id = ?')->execute([$id]);
        foreach ($equipos as $eq) {
            $this->quitarDeEquipo($eq, $tipo, $id);
            $this->db->prepare('INSERT INTO mobiliario_equipo (mobiliario_id, equipo_id) VALUES (?, ?)')->execute([$id, $eq]);
        }
    }

    /** Quita de la PC los muebles de ese tipo (salvo $excepto). Devuelve los ids que se quitaron. */
    private function quitarDeEquipo(int $equipoId, string $tipo, int $excepto = 0): array
    {
        $st = $this->db->prepare('SELECT m.id FROM mobiliario m JOIN mobiliario_equipo r ON r.mobiliario_id = m.id
                                  WHERE r.equipo_id = ? AND LOWER(m.tipo) = LOWER(?) AND m.id <> ?');
        $st->execute([$equipoId, $tipo, $excepto]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $mid) {
            $this->db->prepare('DELETE FROM mobiliario_equipo WHERE mobiliario_id = ? AND equipo_id = ?')->execute([$mid, $equipoId]);
        }
        return $ids;
    }

    /**
     * Pone el mueble $mobId en la PC (o quita el de ese tipo si $mobId es null).
     * Si es silla y estaba en otra PC: con $intercambiar = true la otra PC se queda con la silla
     * que tenía esta; si no, la otra PC queda sin silla.
     * @return int[] ids de las PCs que cambiaron
     */
    public function asignar(int $equipoId, string $tipo, ?int $mobId, bool $intercambiar, int $usuarioId): array
    {
        $tocadas = [$equipoId];
        $this->db->beginTransaction();
        try {
            $anteriores = $this->quitarDeEquipo($equipoId, $tipo, $mobId ?? 0);
            if ($mobId !== null) {
                $ya = $this->db->prepare('SELECT equipo_id FROM mobiliario_equipo WHERE mobiliario_id = ?');
                $ya->execute([$mobId]);
                $otras = array_map('intval', $ya->fetchAll(PDO::FETCH_COLUMN));
                if (self::exclusivo($tipo)) {
                    foreach ($otras as $otra) {
                        if ($otra === $equipoId) continue;
                        $this->db->prepare('DELETE FROM mobiliario_equipo WHERE mobiliario_id = ? AND equipo_id = ?')->execute([$mobId, $otra]);
                        $tocadas[] = $otra;
                        if ($intercambiar && $anteriores) {
                            $this->db->prepare('INSERT INTO mobiliario_equipo (mobiliario_id, equipo_id) VALUES (?, ?)')->execute([$anteriores[0], $otra]);
                        }
                    }
                }
                if (!in_array($equipoId, $otras, true)) {
                    $this->db->prepare('INSERT INTO mobiliario_equipo (mobiliario_id, equipo_id) VALUES (?, ?)')->execute([$mobId, $equipoId]);
                }
                $this->tocar($mobId, $usuarioId);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return array_values(array_unique($tocadas));
    }

    public function cambiarEstado(int $id, string $estado, int $usuarioId): void
    {
        $this->db->prepare('UPDATE mobiliario SET estado = ?, actualizado_en = ?, actualizado_por = ? WHERE id = ?')
                 ->execute([$estado, date('Y-m-d H:i:s'), $usuarioId, $id]);
    }

    private function tocar(int $id, int $usuarioId): void
    {
        $this->db->prepare('UPDATE mobiliario SET actualizado_en = ?, actualizado_por = ? WHERE id = ?')
                 ->execute([date('Y-m-d H:i:s'), $usuarioId, $id]);
    }

    public function eliminar(int $id): void
    {
        // Sus pendientes se conservan, ligados solo al laboratorio.
        $this->db->prepare('UPDATE pendientes SET laboratorio_id = (SELECT laboratorio_id FROM mobiliario WHERE id = ?), mobiliario_id = NULL WHERE mobiliario_id = ? AND equipo_id IS NULL')
                 ->execute([$id, $id]);
        $this->db->prepare('UPDATE pendientes SET mobiliario_id = NULL WHERE mobiliario_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM mobiliario WHERE id = ?')->execute([$id]);
    }

    /**
     * Captura rápida: por cada PC, el número de etiqueta de su silla/mesa.
     * Si el número ya existe se reutiliza ese mueble; si no, se crea. Una mesa con el mismo número
     * en dos PCs queda ligada a las dos.
     * @param array<int,string> $porEquipo equipo_id => número
     * @return array{creados:int, ligados:int}
     */
    public function capturaPorEquipo(int $labId, string $tipo, array $porEquipo, int $usuarioId): array
    {
        $creados = 0; $ligados = 0;
        $ahora = date('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $cache = [];
            foreach ($porEquipo as $eq => $num) {
                $eq = (int)$eq;
                $clave = mb_strtolower($num, 'UTF-8');
                if (!isset($cache[$clave])) {
                    $st = $this->db->prepare('SELECT id, tipo FROM mobiliario WHERE LOWER(num_inventario) = LOWER(?)');
                    $st->execute([$num]);
                    $fila = $st->fetch();
                    if ($fila) {
                        if (mb_strtolower($fila['tipo'], 'UTF-8') !== mb_strtolower($tipo, 'UTF-8')) {
                            throw new DomainException("El número $num ya está registrado como {$fila['tipo']}.");
                        }
                        $cache[$clave] = (int)$fila['id'];
                    } else {
                        // ¿La PC ya tiene uno de ese tipo sin etiqueta? Entonces el número es de ese mismo mueble.
                        $sinNum = $this->db->prepare('SELECT m.id FROM mobiliario m JOIN mobiliario_equipo r ON r.mobiliario_id = m.id
                                                      WHERE r.equipo_id = ? AND LOWER(m.tipo) = LOWER(?) AND m.num_inventario IS NULL');
                        $sinNum->execute([$eq, $tipo]);
                        $existente = $sinNum->fetchColumn();
                        if ($existente) {
                            $this->db->prepare('UPDATE mobiliario SET num_inventario = ?, actualizado_en = ?, actualizado_por = ? WHERE id = ?')
                                     ->execute([$num, $ahora, $usuarioId, (int)$existente]);
                            $cache[$clave] = (int)$existente;
                        } else {
                            $this->db->prepare('INSERT INTO mobiliario (laboratorio_id, tipo, num_inventario, estado, actualizado_en, actualizado_por) VALUES (?, ?, ?, ?, ?, ?)')
                                     ->execute([$labId, $tipo, $num, 'bueno', $ahora, $usuarioId]);
                            $id = (int)$this->db->lastInsertId();
                            if ($id === 0) $id = (int)$this->db->query('SELECT MAX(id) FROM mobiliario')->fetchColumn();
                            $cache[$clave] = $id;
                            $creados++;
                        }
                    }
                }
                $mid = $cache[$clave];
                $this->quitarDeEquipo($eq, $tipo, $mid);
                if (self::exclusivo($tipo)) {
                    $this->db->prepare('DELETE FROM mobiliario_equipo WHERE mobiliario_id = ? AND equipo_id <> ?')->execute([$mid, $eq]);
                }
                $ya = $this->db->prepare('SELECT COUNT(*) FROM mobiliario_equipo WHERE mobiliario_id = ? AND equipo_id = ?');
                $ya->execute([$mid, $eq]);
                if (!(int)$ya->fetchColumn()) {
                    $this->db->prepare('INSERT INTO mobiliario_equipo (mobiliario_id, equipo_id) VALUES (?, ?)')->execute([$mid, $eq]);
                }
                $ligados++;
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['creados' => $creados, 'ligados' => $ligados];
    }

    /**
     * Registra (sin etiqueta) una silla para cada PC que no tenga, y una mesa por cada $porMesa lugares
     * seguidos de la misma fila (lugares 1-2, 3-4…) cuyas PCs aún no tengan mesa.
     * @return array{sillas:int, mesas:int}
     */
    public function generarPorPC(int $labId, bool $sillas, bool $mesas, int $porMesa, int $usuarioId): array
    {
        $ahora = date('Y-m-d H:i:s');
        $st = $this->db->prepare('SELECT e.id, l.fila, l.columna FROM equipos e LEFT JOIN lugares l ON l.id = e.lugar_id
                                  WHERE e.laboratorio_id = ? ORDER BY l.fila, l.columna, e.numero');
        $st->execute([$labId]);
        $equipos = $st->fetchAll();
        $tiene = function (int $eq, string $tipo): bool {
            $q = $this->db->prepare('SELECT COUNT(*) FROM mobiliario m JOIN mobiliario_equipo r ON r.mobiliario_id = m.id WHERE r.equipo_id = ? AND LOWER(m.tipo) = LOWER(?)');
            $q->execute([$eq, $tipo]);
            return (int)$q->fetchColumn() > 0;
        };
        $nuevo = function (string $tipo, ?string $ubic, array $eqs) use ($labId, $ahora, $usuarioId): void {
            $this->db->prepare('INSERT INTO mobiliario (laboratorio_id, tipo, num_inventario, estado, ubicacion, actualizado_en, actualizado_por) VALUES (?, ?, NULL, ?, ?, ?, ?)')
                     ->execute([$labId, $tipo, 'bueno', $ubic, $ahora, $usuarioId]);
            $id = (int)$this->db->lastInsertId();
            if ($id === 0) $id = (int)$this->db->query('SELECT MAX(id) FROM mobiliario')->fetchColumn();
            foreach ($eqs as $eq) {
                $this->db->prepare('INSERT INTO mobiliario_equipo (mobiliario_id, equipo_id) VALUES (?, ?)')->execute([$id, $eq]);
            }
        };

        $n = ['sillas' => 0, 'mesas' => 0];
        $this->db->beginTransaction();
        try {
            if ($sillas) {
                foreach ($equipos as $e) {
                    if ($tiene((int)$e['id'], 'Silla')) continue;
                    $nuevo('Silla', null, [(int)$e['id']]);
                    $n['sillas']++;
                }
            }
            if ($mesas) {
                $grupos = [];
                foreach ($equipos as $e) {
                    if ($e['fila'] === null) continue;   // sin ubicar en el mapa: no se sabe con quién comparte
                    $k = $e['fila'] . '-' . intdiv((int)$e['columna'] - 1, max(1, $porMesa));
                    $grupos[$k]['fila'] = (int)$e['fila'];
                    $grupos[$k]['eqs'][] = (int)$e['id'];
                }
                foreach ($grupos as $g) {
                    $libres = array_values(array_filter($g['eqs'], fn($eq) => !$tiene($eq, 'Mesa')));
                    if (!$libres) continue;
                    $nuevo('Mesa', 'Fila ' . $g['fila'], $libres);
                    $n['mesas']++;
                }
            }
            $this->db->commit();
        } catch (Throwable $ex) {
            $this->db->rollBack();
            throw $ex;
        }
        return $n;
    }
}
