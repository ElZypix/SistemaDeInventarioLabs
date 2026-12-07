-- =============================================================================
-- SIGLAB · Migración a la versión 1.9 (MySQL local)
--  · Préstamos de PCs, partes de PCs (monitor, teclado, mouse) y mobiliario
-- Ejecutar UNA sola vez sobre la base de la versión 1.8.
-- (En línea no hace falta: Render la aplica sola al arrancar.)
-- =============================================================================
SET NAMES utf8mb4;
USE `siglab_db`;

-- Préstamos: a quién, cuándo sale y cuándo debe regresar.
CREATE TABLE IF NOT EXISTS `prestamos` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `laboratorio_id`      INT UNSIGNED NOT NULL,
  `solicitante`         VARCHAR(120) NOT NULL,
  `tipo_solicitante`    VARCHAR(20)  NOT NULL DEFAULT 'docente',
  `area`                VARCHAR(120) NULL,
  `contacto`            VARCHAR(80)  NULL,
  `observaciones`       VARCHAR(255) NULL,
  `salida`              DATETIME NOT NULL,
  `devolucion_esperada` DATETIME NOT NULL,
  `devuelto_en`         DATETIME NULL,
  `obs_devolucion`      VARCHAR(255) NULL,
  `entrego_por`         INT UNSIGNED NULL,
  `recibio_por`         INT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  KEY `ix_prestamos_activos` (`devuelto_en`, `devolucion_esperada`),
  CONSTRAINT `fk_prest_lab`  FOREIGN KEY (`laboratorio_id`) REFERENCES `laboratorios` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_prest_ent`  FOREIGN KEY (`entrego_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_prest_rec`  FOREIGN KEY (`recibio_por`) REFERENCES `usuarios` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Qué se prestó: una PC (completa o una parte: monitor, teclado, mouse) o un mueble.
-- `descripcion` guarda el nombre al momento del préstamo para que el historial no cambie.
CREATE TABLE IF NOT EXISTS `prestamo_articulos` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `prestamo_id`    INT UNSIGNED NOT NULL,
  `equipo_id`      INT UNSIGNED NULL,
  `parte`          VARCHAR(12)  NULL,
  `mobiliario_id`  INT UNSIGNED NULL,
  `descripcion`    VARCHAR(160) NOT NULL,
  `estado_regreso` VARCHAR(12)  NULL,
  PRIMARY KEY (`id`),
  KEY `ix_part_prest` (`prestamo_id`),
  KEY `ix_part_equipo` (`equipo_id`),
  KEY `ix_part_mob` (`mobiliario_id`),
  CONSTRAINT `fk_part_prest` FOREIGN KEY (`prestamo_id`) REFERENCES `prestamos` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_part_eq`    FOREIGN KEY (`equipo_id`) REFERENCES `equipos` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_part_mob`   FOREIGN KEY (`mobiliario_id`) REFERENCES `mobiliario` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Ajustes generales (clave/valor): último respaldo, perfil base por laboratorio
-- -----------------------------------------------------------------------------
