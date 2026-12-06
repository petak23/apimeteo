<?php

declare(strict_types=1);

namespace App\Model;

use Nette;
use Nette\Database;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;
use Nette\Security\User;
use Nette\Utils\DateTime;
use App\Services\Logger;

/**
 * Model, ktorý sa stará o tabuľku sensors
 * 
 * Posledna zmena 19.07.2026
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2022 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.5
 */
class PV_Sensors extends Table
{
	protected string $tableName = 'sensors';

	/**
	 * @param Database\Context $db
	 * @throws Nette\InvalidStateException */
	public function __construct(Database\Explorer $db, User $user)
	{
		$this->connection = $db;
		$this->user = $user;
	}

	/** Email prihláseného užívateľa z dát identity (pre audit log), alebo null. */
	private function identityEmail(): mixed
	{
		$identity = $this->user->getIdentity();
		return $identity instanceof Nette\Security\SimpleIdentity ? ($identity->getData()['email'] ?? null) : null;
	}

	public function getDeviceSensors(int $deviceId, int $monitoring = 0, string $order = 'id ASC'): Selection
	{
		$sensors = $this->findBy(['device_id' => $deviceId])->order($order);

		foreach ($sensors as $sensor) {
			$warningIcon = 0;
			if ($sensor->last_data_time) {
				$utime = (DateTime::from($sensor->last_data_time))->getTimestamp();
				if (time() - $utime > $sensor->msg_rate) {
					$warningIcon = $monitoring == 1 ? 1 : 2;
				}
			}
			if ($warningIcon != $sensor->warning_icon) $sensor->update(['warning_icon' => $warningIcon]);
		}

		return $sensors;
	}

	/**
	 * Info o senzore
	 * @param int $sensorId
	 * @param bool $return_as_array
	 * @return ActiveRow|array|null
	 */
	public function getSensor(int $sensorId, bool $return_as_array = false): ActiveRow|array|null
	{
		$sensor = $this->find($sensorId);
		if ($sensor === null && $return_as_array) {
			return ['status' => 404, 'message' => 'Sensor s id ' . $sensorId . ' sa nenašiel.'];
		}
		if ($return_as_array) {
			$out = $sensor->toArray();

			//dumpe($sensor, $out);
			$out['status'] = 200;
			$out['dev_name'] = $sensor->device->name;
			$out['dev_desc'] = $sensor->device->desc;
			$out['user_id'] = $sensor->device->user_id;
			$out['unit'] = $sensor->value_types->unit;
			$sensor = $out;
		}
		return $sensor;
	}

	/**
	 * sensor_id	pocet	name	desc
	 */
	public function getDataStatsMeasures(int $id): array
	{
		return $this->connection->fetchAll('
			select d.*, s.name, s.desc
			from (
				select sensor_id, count(*) as pocet
				from measures
				where sensor_id in (select id from sensors where device_id = ?)
				group by sensor_id
			) d
				
			left outer join sensors s on d.sensor_id = s.id
				
			order by s.name
		', $id);
	}

	/**
	 * sensor_id	pocet	name	desc
	 */
	public function getDataStatsSumdata(int $id): array
	{
		return $this->connection->fetchAll('
						select 
						d.*, s.name, s.desc
						from 
						(
						select sensor_id, count(*) as pocet
						from sumdata
						where 
						sensor_id in (select id from sensors where device_id = ?)
						group by sensor_id
						) d
						
						left outer join sensors s
						on d.sensor_id = s.id
						
						order by s.name
				', $id);
	}

	public function updateSensor(int $id, array $values): void
	{
		$outvalues = [];
		$outvalues['desc'] = $values['desc'];
		$outvalues['display_nodata_interval'] = $values['display_nodata_interval'];
		$outvalues['preprocess_data'] = $values['preprocess_data'];
		$outvalues['preprocess_factor'] =  ($values['preprocess_data'] == '1' ? $values['preprocess_factor'] : "1");

		if (isset($values['warn_max'])) {
			$outvalues['warn_max'] = $values['warn_max'];
			$outvalues['warn_max_val'] = ($values['warn_max'] == '1' ? $values['warn_max_val'] : 0);
			$outvalues['warn_max_val_off'] = ($values['warn_max'] == '1' ? $values['warn_max_val_off'] : 0);
			$outvalues['warn_max_after'] = ($values['warn_max'] == '1' ? $values['warn_max_after'] : 0);
			$outvalues['warn_max_text'] = $values['warn_max_text'];
			$outvalues['warn_min'] = $values['warn_min'];
			$outvalues['warn_min_val'] = ($values['warn_min'] == '1' ? $values['warn_min_val'] : 0);
			$outvalues['warn_min_val_off'] = ($values['warn_min'] == '1' ? $values['warn_min_val_off'] : 0);
			$outvalues['warn_min_after'] = ($values['warn_min'] == '1' ? $values['warn_min_after'] : 0);
			$outvalues['warn_min_text'] = $values['warn_min_text'];
		}

		$this->find($id)->update($outvalues);
	}

	/**
	 * Vráti sensor pre daný kanál.
	 */
	public function getSensorByChannel(int $deviceId, int $channel): ActiveRow|null
	{
		return $this->findOneBy(['device_id'=>$deviceId, 'id'=>$channel]); //'channel_id'=>$channel
	}

	public function getSensors(int $userId): array
	{
		$sensors = [];
		$result = $this->findBy(["device.user_id" => $userId]);

		foreach ($result as $row) {
			$sensors[$row->id] = array_merge( $row->toArray(), [
				"dev_name" => $row->device->name,
				"dev_desc" => $row->device->desc,
				"user_id" => $row->device->user_id,
				"unit" => $row->value_types->unit,
				"last_data_time" => $row->last_data_time ? $row->last_data_time->format('d.m.Y H:i:s') : null,
				"warn_noaction_fired" => $row->warn_noaction_fired !=null ? $row->warn_noaction_fired->format('d.m.Y H:i:s') : null,
			]);
		}

		return $sensors;
	}

	/**
	 * @param int $id
	 * @return array{status: int, message: string, sensor: array|null}
	 */
	public function getAndCheckSensorAccess(int $id): array {
		$sensor = $this->getSensor($id, true);
		// getSensor() pri nenájdení vracia pole so status 404 (v PHP pravdivé), nie null
		if (!is_array($sensor) || ($sensor['status'] ?? 0) != 200) {
			return ["status" => 404, "message" => "Senzor sa nenašiel", 'sensor' => null];
		} elseif (!$this->user->isLoggedIn()) {
			return ["status" => 401, "message" => "Pre prístup k tomuto senzoru sa musíte prihlásiť!", 'sensor' => null];
		} elseif ($this->user->id != $sensor['user_id']) {
			Logger::log('audit', Logger::ERROR,
				sprintf("Užívateľ #%s (%s) sa pokúšal o prístup k senzoru #%s, ktorý patrí užívateľovi #%s", $this->user->id, $this->identityEmail(), $id, $sensor['user_id']));
			$this->user->logout(true);
			return ["status" => 500, "message" => "K tomuto senzoru nemáte oprávnený prístup!", 'sensor' => null];
		} else {
			unset($sensor['status']);
			return ['status' => 200, 'message' => 'OK', 'sensor' => $sensor];
		}
	}

	/**
	 * Zmaže senzor so všetkými závislými údajmi (merania, súhrny, notifikácie a grafy, ktoré ho obsahujú).
	 * Beží v transakcii – pri chybe sa nezmaže nič (vnorené volanie z PV_Devices::deleteDevice beží v jej transakcii). */
	public function deleteSensor(int $id): void {
		$this->connection->transaction(function () use ($id): void {
			$this->connection->query('DELETE FROM measures WHERE sensor_id = ?', $id);
			$this->connection->query('DELETE FROM sumdata WHERE sensor_id = ?', $id);
			// notifications má cudzí kľúč na sensors – bez zmazania by DELETE senzora zlyhal
			$this->connection->query('DELETE FROM notifications WHERE id_sensor = ?', $id);

			// Nájde všetky views, ktoré obsahujú daný senzor
			$viewIds = $this->connection->table('view_detail')
				->where('FIND_IN_SET(?, sensor_ids)', $id)
				->select('id_view')
				->fetchPairs(null, 'id_view');

			if ($viewIds) {
				// Najprv detaily
				$this->connection->table('view_detail')
						->where('id_view', $viewIds)
						->delete();

				// Potom samotné views
				$this->connection->table('views')
						->where('id', $viewIds)
						->delete();
			}
			$this->connection->query('DELETE FROM sensors WHERE id = ?', $id);
		});
	}
}
