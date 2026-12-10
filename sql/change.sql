-- 1️⃣ Vloženie záznamu 'Json' do user_resource, iba ak ešte neexistuje
INSERT INTO user_resource (name)
SELECT 'Json'
WHERE NOT EXISTS (
		SELECT 1 FROM user_resource WHERE name = 'Json'
);

-- 2️⃣ Vloženie oprávnenia pre 'Json' do user_permission, iba ak ešte neexistuje
INSERT INTO user_permission (id_user_roles, id_user_resource, actions)
SELECT 1, ur.id, NULL
FROM user_resource ur
WHERE ur.name = 'Json'
	AND NOT EXISTS (
			SELECT 1
			FROM user_permission up
			WHERE up.id_user_roles = 1
				AND up.id_user_resource = ur.id
	);

-- 2026-01-29

INSERT INTO `user_resource` (`name`)
VALUES ('View');

INSERT INTO `user_permission` (`id_user_roles`, `id_user_resource`, `actions`)
VALUES ('3', '14', NULL);

ALTER TABLE `view_source`
CHANGE `id` `id` int NOT NULL COMMENT 'Index' AUTO_INCREMENT PRIMARY KEY FIRST,
CHANGE `desc` `desc` varchar(255) COLLATE 'utf32_bin' NOT NULL COMMENT 'Popis' AFTER `id`,
CHANGE `short_desc` `short_desc` varchar(255) COLLATE 'utf32_bin' NOT NULL COMMENT 'Krátky popis' AFTER `desc`;

ALTER TABLE `view_detail`
CHANGE `view_source_id` `id_view_source` int(11) NOT NULL COMMENT 'Which kind of data to load (references to VIEW_SOURCE)' AFTER `y_axis`,
ADD FOREIGN KEY (`id_view_source`) REFERENCES `view_source` (`id`);

ALTER TABLE `view_detail`
CHANGE `view_id` `id_view` smallint(6) NOT NULL COMMENT 'Reference to VIEWS' AFTER `id`,
ADD FOREIGN KEY (`id_view`) REFERENCES `views` (`id`);

-- 2026-02-24

INSERT INTO user_resource (name)
SELECT 'Sensors'
WHERE NOT EXISTS (
		SELECT 1 FROM user_resource WHERE name = 'Sensors'
);
INSERT INTO user_permission (id_user_roles, id_user_resource, actions)
SELECT 1, ur.id, NULL
FROM user_resource ur
WHERE ur.name = 'Sensors'
	AND NOT EXISTS (
			SELECT 1
			FROM user_permission up
			WHERE up.id_user_roles = 1
				AND up.id_user_resource = ur.id
	);

UPDATE `user_permission` SET `id_user_resource` = '15' WHERE `id` = '7';

-- 2026-02-25

INSERT INTO user_resource (name)
SELECT 'Chart'
WHERE NOT EXISTS (
		SELECT 1 FROM user_resource WHERE name = 'Chart'
);
INSERT INTO user_permission (id_user_roles, id_user_resource, actions)
SELECT 1, ur.id, NULL
FROM user_resource ur
WHERE ur.name = 'Chart'
	AND NOT EXISTS (
			SELECT 1
			FROM user_permission up
			WHERE up.id_user_roles = 1
				AND up.id_user_resource = ur.id
	);

-- 2026-04-23 11:20:16

SET NAMES utf8;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';

DROP TABLE IF EXISTS `sensor_classeses`;
CREATE TABLE `sensor_classeses` (
  `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'Index',
  `desc` varchar(50) NOT NULL COMMENT 'Popis',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf32 COLLATE=utf32_bin COMMENT='Druh merania senzora';

INSERT INTO `sensor_classeses` (`id`, `desc`) VALUES
(1,	'CONTINUOUS_MINMAXAVG'),
(2,	'CONTINUOUS'),
(3,	'IMPULSE_SUM'),
(4,	'RAIN_SUM');

-- 2026-04-29

INSERT INTO user_resource (name)
SELECT 'Crontask'
WHERE NOT EXISTS (
		SELECT 1 FROM user_resource WHERE name = 'Crontask'
);
INSERT INTO user_permission (id_user_roles, id_user_resource, actions)
SELECT 1, ur.id, NULL
FROM user_resource ur
WHERE ur.name = 'Crontask'
	AND NOT EXISTS (
			SELECT 1
			FROM user_permission up
			WHERE up.id_user_roles = 1
				AND up.id_user_resource = ur.id
	);

-- 2026-05-29

TRUNCATE TABLE `notifications`;

ALTER TABLE `notifications`
CHANGE `rauser_id` `id_user_main` smallint(6) NULL COMMENT 'Id užívateľa' AFTER `id`,
CHANGE `device_id` `id_devices` smallint(6) NULL COMMENT 'Id zariadenia' AFTER `id_user_main`,
CHANGE `sensor_id` `id_sensor` smallint(6) NULL COMMENT 'Id senzora' AFTER `id_devices`,
ADD FOREIGN KEY (`id_user_main`) REFERENCES `user_main` (`id`),
ADD FOREIGN KEY (`id_devices`) REFERENCES `devices` (`id`),
ADD FOREIGN KEY (`id_sensor`) REFERENCES `sensors` (`id`);

-- 2026-09-21

SET NAMES utf8;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';

DROP TABLE IF EXISTS `sensor_classeses`;
CREATE TABLE `sensor_classeses` (
  `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'Index',
  `desc` varchar(50) NOT NULL COMMENT 'Popis',
  `description` varchar(100) DEFAULT NULL COMMENT 'Dlhší popis hodnoty',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf32 COLLATE=utf32_bin COMMENT='Druh merania senzora';

INSERT INTO `sensor_classeses` (`id`, `desc`, `description`) VALUES
(1,	'CONTINUOUS_MINMAXAVG',	'Meranie spojitej hodnoty (typicky teplota, ...). Z nameraných hodnôt sa počítajú sumárne data.'),
(2,	'CONTINUOUS',	'Meranie spojitej hodnoty (typicky teplota, ...).'),
(3,	'IMPULSE_SUM',	'Impulzné meranie (typicky impulzný výstup plynomeru, zrážkomer). Meria počet impulzov.'),
(4,	'RAIN_SUM',	'Súhrn zrážok (typicky zrážkomer). Meria celkové množstvo zrážok.');

ALTER TABLE `device_classes`
RENAME TO `sensor_classes`;

ALTER TABLE `sensors`
CHANGE `device_class` `id_sensor_classes` int(11) NOT NULL DEFAULT '1' COMMENT 'Druh merania senzora' AFTER `name`,
ADD FOREIGN KEY (`id_sensor_classes`) REFERENCES `sensor_classes` (`id`);

-- 2026-10-20

ALTER TABLE `measures`
CHANGE `sensor_id` `sensor_id` smallint(6) NOT NULL COMMENT 'Id senzora' AFTER `id`,
ADD FOREIGN KEY (`sensor_id`) REFERENCES `sensors` (`id`);

ALTER TABLE `sumdata`
CHANGE `sensor_id` `sensor_id` smallint(6) NOT NULL COMMENT 'Id senzora' AFTER `id`,
ADD FOREIGN KEY (`sensor_id`) REFERENCES `sensors` (`id`);

-- OK - done

-- 2026-11-30
ALTER TABLE `sensors`
ADD `order` smallint(6) NOT NULL DEFAULT '1' COMMENT 'Poradie zobrazovania senzorov' AFTER `channel_id`;

UPDATE `sensors` SET `order` = '5' WHERE `id` = '13';
UPDATE `sensors` SET `order` = '6' WHERE `id` = '14';
UPDATE `sensors` SET `order` = '3' WHERE `id` = '15';
UPDATE `sensors` SET `order` = '7' WHERE `id` = '16';
UPDATE `sensors` SET `order` = '8' WHERE `id` = '17';
UPDATE `sensors` SET `order` = '9' WHERE `id` = '18';
UPDATE `sensors` SET `order` = '2' WHERE `id` = '19';
UPDATE `sensors` SET `order` = '4' WHERE `id` = '20';

-- 2026-12-07

INSERT INTO `user_permission` (`id_user_roles`, `id_user_resource`, `actions`)
VALUES ('3', '10', NULL);

UPDATE `user_permission` SET `actions` = 'default' WHERE `id_user_resource` = '10' AND `id` = '13';

-- 2026-12-08
-- Rola active si môže zmeniť vlastné heslo (akcia Users:passwordchange)
UPDATE `user_permission` up
JOIN `user_resource` ur ON ur.`id` = up.`id_user_resource`
SET up.`actions` = CONCAT(up.`actions`, ',passwordchange')
WHERE ur.`name` = 'Users' AND up.`id_user_roles` = 3
	AND FIND_IN_SET('passwordchange', up.`actions`) = 0;
