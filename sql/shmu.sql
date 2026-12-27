-- 2026-12-20 Dáta zo stanice SHMÚ (Gánovce) z open data feedu opendata.shmu.sk
-- Zdroj: SHMÚ, licencia CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/deed.sk)
-- data_time je v lokálnom čase Europe/Prague (zdroj ho dodáva v UTC, model ho prevádza).

CREATE TABLE `shmu` (
  `id` int NOT NULL AUTO_INCREMENT,
  `station_id` int NOT NULL COMMENT 'ind_kli - klimatologický indikatív stanice SHMÚ',
  `data_time` datetime NOT NULL COMMENT 'Čas merania (Europe/Prague)',
  `server_time` datetime NOT NULL COMMENT 'Čas stiahnutia (Europe/Prague)',
  `t` double DEFAULT NULL COMMENT 'Teplota vzduchu 2 m [°C]',
  `tprz` double DEFAULT NULL COMMENT 'Teplota pri zemi [°C]',
  `vlh_rel` double DEFAULT NULL COMMENT 'Relatívna vlhkosť [%]',
  `tlak` double DEFAULT NULL COMMENT 'Tlak vzduchu [hPa]',
  `vie_pr_rych` double DEFAULT NULL COMMENT 'Priemerná rýchlosť vetra [m/s]',
  `vie_max_rych` double DEFAULT NULL COMMENT 'Maximálna rýchlosť vetra [m/s]',
  `vie_pr_smer` double DEFAULT NULL COMMENT 'Priemerný smer vetra [°]',
  `zra_uhrn` double DEFAULT NULL COMMENT 'Úhrn zrážok [mm]',
  `zglo` double DEFAULT NULL COMMENT 'Globálne žiarenie',
  `sneh_pokr` double DEFAULT NULL COMMENT 'Výška snehovej pokrývky [cm]',
  PRIMARY KEY (`id`),
  UNIQUE KEY `station_id_data_time` (`station_id`,`data_time`),
  KEY `data_time` (`data_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Aktuálne dáta zo staníc SHMÚ (open data, CC BY 4.0)';
