-- =============================================================================
-- SIGLAB · Migración a la versión 1.10 (MySQL local)
--  · Pendientes que no son de una PC (de un artículo o del laboratorio)
--  · En los préstamos: qué PC se vio afectada y el estado que tenía antes
-- Ejecutar UNA sola vez sobre la base de la versión 1.9.
-- (En línea no hace falta: Render la aplica sola al arrancar.)
-- =============================================================================
SET NAMES utf8mb4;
USE `siglab_db`;

ALTER TABLE `pendientes`
  MODIFY `equipo_id` INT UNSIGNED NULL,
  ADD COLUMN `laboratorio_id` INT UNSIGNED NULL AFTER `equipo_id`,
  ADD COLUMN `mobiliario_id`  INT UNSIGNED NULL AFTER `laboratorio_id`,
  ADD KEY `ix_pendientes_lab` (`laboratorio_id`, `hecho`),
  ADD KEY `ix_pendientes_mob` (`mobiliario_id`),
  ADD CONSTRAINT `fk_pend_lab` FOREIGN KEY (`laboratorio_id`) REFERENCES `laboratorios` (`id`) ON DELETE CASCADE;

ALTER TABLE `prestamo_articulos`
  ADD COLUMN `equipo_afectado_id` INT UNSIGNED NULL AFTER `estado_regreso`,
  ADD COLUMN `pc_estado`     VARCHAR(8)   NULL AFTER `equipo_afectado_id`,
  ADD COLUMN `estado_previo` VARCHAR(8)   NULL AFTER `pc_estado`,
  ADD COLUMN `motivo_previo` VARCHAR(200) NULL AFTER `estado_previo`,
  ADD KEY `ix_part_afectado` (`equipo_afectado_id`),
  ADD CONSTRAINT `fk_part_afect` FOREIGN KEY (`equipo_afectado_id`) REFERENCES `equipos` (`id`) ON DELETE SET NULL;
