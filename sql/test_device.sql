SET NAMES utf8;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';

INSERT INTO `devices` (`id`, `passphrase`, `name`, `desc`, `first_login`, `last_login`, `last_bad_login`, `user_id`, `json_token`, `blob_token`, `monitoring`, `app_name`, `uptime`, `rssi`, `config_ver`, `config_data`, `last_ip`) VALUES
(4,	'0162d3646de7a42c3fd5b3fe8f75d50c',	'AA:testdevice',	'Testovacie zariadenie',	NULL,	'2026-11-28 19:50:11',	NULL,	1,	'CgxbLw562bE8z8qMFIW9gP5RuSWjdpLRxUMGVU3I',	'HnZwiPE2itUEVt5oow7Pv15XWCLaIC356qcv2M76',	0,	'TestApp, 2026-11-28',	50296,	NULL,	NULL,	NULL,	'::1');

INSERT INTO `sensors` (`id`, `device_id`, `channel_id`, `name`, `id_sensor_classes`, `id_value_types`, `msg_rate`, `desc`, `display_nodata_interval`, `preprocess_data`, `preprocess_factor`, `last_data_time`, `last_out_value`, `data_session`, `imp_count`, `warn_max`, `warn_max_after`, `warn_max_val`, `warn_max_val_off`, `warn_max_text`, `warn_max_fired`, `warn_max_sent`, `warn_min`, `warn_min_after`, `warn_min_val`, `warn_min_val_off`, `warn_min_text`, `warn_min_fired`, `warn_min_sent`, `warn_noaction_fired`, `warning_icon`) VALUES
(21,	4,	NULL,	'te_test',	1,	1,	3600,	NULL,	7200,	0,	NULL,	'2026-11-28 19:50:10',	6.58,	NULL,	NULL,	0,	0,	NULL,	NULL,	NULL,	NULL,	0,	0,	0,	NULL,	NULL,	NULL,	NULL,	0,	NULL,	2);
