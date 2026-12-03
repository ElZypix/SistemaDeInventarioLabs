-- =============================================================================
-- SIGLAB · Migración a la versión 1.8 (MySQL local)
--  · Mobiliario: sillas, mesas, escritorios, pizarrones, aires, proyectores...
--  · Cada mueble puede ligarse a PCs (silla → 1 PC, mesa → varias PCs)
-- Ejecutar UNA sola vez sobre la base de la versión 1.7.
-- (En línea no hace falta: Render la aplica sola al arrancar.)
-- =============================================================================
SET NAMES utf8mb4;
USE `siglab_db`;

-- Mobiliario y equipo de apoyo (sillas, mesas, escritorios, pizarrones, aires, proyectores...).
-- num_inventario es el número de la etiqueta del Tec (libre; puede quedar vacío si aún no se captura).
CREATE TABLE IF NOT EXISTS `mobiliario` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `laboratorio_id`  INT UNSIGNED NOT NULL,
  `tipo`            VARCHAR(60)  NOT NULL,
  `num_inventario`  VARCHAR(60)  NULL,
  `descripcion`     VARCHAR(160) NULL,
  `estado`          VARCHAR(12)  NOT NULL DEFAULT 'bueno',
  `ubicacion`       VARCHAR(80)  NULL,
  `observaciones`   VARCHAR(255) NULL,
  `actualizado_en`  DATETIME NOT NULL,
  `actualizado_por` INT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mobiliario_num` (`num_inventario`),
  KEY `ix_mobiliario_lab` (`laboratorio_id`, `tipo`),
  CONSTRAINT `fk_mob_lab` FOREIGN KEY (`laboratorio_id`) REFERENCES `laboratorios` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mob_usr` FOREIGN KEY (`actualizado_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A qué PC(s) está ligado cada mueble: una silla a una PC; una mesa a las PCs que tiene encima.
CREATE TABLE IF NOT EXISTS `mobiliario_equipo` (
  `mobiliario_id` INT UNSIGNED NOT NULL,
  `equipo_id`     INT UNSIGNED NOT NULL,
  PRIMARY KEY (`mobiliario_id`, `equipo_id`),
  KEY `ix_mobeq_equipo` (`equipo_id`),
  CONSTRAINT `fk_mobeq_mob` FOREIGN KEY (`mobiliario_id`) REFERENCES `mobiliario` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mobeq_eq`  FOREIGN KEY (`equipo_id`) REFERENCES `equipos` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Ajustes generales (clave/valor): último respaldo, perfil base por laboratorio
-- -----------------------------------------------------------------------------
