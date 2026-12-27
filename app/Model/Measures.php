<?php

declare(strict_types=1);

namespace App\Model;

use Nette\Utils\DateTime;

/**
 * Model, ktory sa stara o tabulku measures
 * 
 * Posledna zmena 17.07.2026
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2021 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.1
 */
class Measures extends Table
{
	protected string $tableName = 'measures';

	public function getMeasures(int $id_sensor, int $limit = 50): array
	{
		$m = $this->findBy(['sensor_id' => $id_sensor])->order("id DESC")->limit($limit);
		$out = [];
		foreach ($m as $k => $v) {
			$out[] = $v->toArray();
		}
		return $out;
	}

	public function getLastMeasure(int $id_sensor): array
	{
		$m = $this->findBy(['sensor_id' => $id_sensor])->order("data_time DESC")->limit(1)->fetch();
		if ($m === null) {
			return ['status' => 404, 'message' => 'Meranie pre senzor s id: ' . $id_sensor . ' sa nenašlo.'];
		}
		return $m->toArray();
	}

	/**
	 * Minimálna a maximálna nameraná hodnota senzorov za aktuálny kalendárny deň aj s časom dosiahnutia.
	 * Berie sa priamo z measures, lebo sumdata sa dopočítavajú až cronom.
	 * Ak sa hodnota opakuje, platí čas prvého výskytu (rovnako ako pri sumdata).
	 * @param int[] $sensorIds
	 * @return array<int, array{min_val: float, min_time: string, max_val: float, max_time: string}> kľúčom je id senzora;
	 *         senzor bez dnešných meraní v poli chýba */
	public function getTodayMinMax(array $sensorIds): array
	{
		if (!$sensorIds) {
			return [];
		}

		$rows = $this->findAll()
			->select('sensor_id, data_time, out_value')
			->where('sensor_id', $sensorIds)
			->where('data_time >= ?', new DateTime('today'))
			->where('data_time < ?', new DateTime('tomorrow'))
			->where('out_value IS NOT NULL')
			->order('data_time ASC');

		$out = [];
		foreach ($rows as $row) {
			$id = (int) $row->sensor_id;
			$value = (float) $row->out_value;
			$time = $this->formatDateTimeValue($row->data_time, 'H:i');
			if (!isset($out[$id])) {
				$out[$id] = ['min_val' => $value, 'min_time' => $time, 'max_val' => $value, 'max_time' => $time];
				continue;
			}
			if ($value < $out[$id]['min_val']) {
				$out[$id]['min_val'] = $value;
				$out[$id]['min_time'] = $time;
			}
			if ($value > $out[$id]['max_val']) {
				$out[$id]['max_val'] = $value;
				$out[$id]['max_time'] = $time;
			}
		}
		return $out;
	}
}
