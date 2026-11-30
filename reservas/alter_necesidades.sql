-- Migration: añadir columna necesidades especiales a la tabla reservas
-- Ejecuta en phpMyAdmin si ya tienes la tabla creada

ALTER TABLE `reservas`
    ADD COLUMN `necesidades` VARCHAR(255) NULL DEFAULT NULL AFTER `idioma`;
