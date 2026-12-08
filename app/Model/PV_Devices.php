<?php

declare(strict_types=1);

namespace App\Model;

use App\Model;
use App\Services\Logger;
use Nette;
use Nette\Database;
use Nette\Utils\DateTime;
use function is_array, array_merge;

/**
 * Model, ktory sa stara o tabulku devices
 * 
 * Posledna zmena 29.10.2026
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.1.4
 */
class PV_Devices
{
	use Nette\SmartObject;

	/** Zariadenie, ktorého údaje sú verejné aj pre neprihlásených (Devices:deviceone, Sensors:measureslast) */
	public const PUBLIC_DEVICE_ID = 1;

	private Database\Explorer $database;
	private Model\PV_Sessions $pv_sessions;
	private Model\PV_Sumdata $sumdata;

	private Model\PV_Sensors $pv_sensors;

	public function __construct(
		Database\Explorer $database,
		Model\PV_Sensors $pv_sensors,
		Model\PV_Sessions $sessions,
		Model\PV_Sumdata $sumdata
	) {
		$this->database = $database;
		$this->sumdata = $sumdata;
		$this->pv_sessions = $sessions;
		$this->pv_sensors = $pv_sensors;
	}

	/**
	 * Vždy nová Selection nad tabuľkou devices.
	 * Selection sa pri where() mení, preto sa nesmie ukladať do vlastnosti a opakovane používať. */
	private function devices(): Database\Table\Selection
	{
		return $this->database->table("devices");
	}

	/** Stĺpce devices, ktoré sa nesmú vracať v JSON odpovediach (výnimka: Devices:device pre vlastníka) */
	private const SECRET_COLUMNS = ['passphrase', 'json_token', 'blob_token'];

	/**
	 * Odstráni z údajov zariadenia passphrase a tokeny.
	 * @param array<string, mixed> $device
	 * @return array<string, mixed> */
	public function withoutSecrets(array $device): array
	{
		return array_diff_key($device, array_flip(self::SECRET_COLUMNS));
	}

	public function getDevicesUser(int $userId): array
	{
		$rc = new VDevices();
		// načítame zariadenia

		$result = $this->devices()->where(['user_id' => $userId])->order('id ASC');

		if ($result->count() > 0) {
			$out = [];
			foreach ($result as $row) {
				$_o = $this->_deviceInfo($row, true, true);
				if ($_o['status'] == 200) $out[$_o['data']['id']] = $_o['data'];
				else $out[$row->id] = [];
			}
			return ['status' => 200, 'message' => "", 'data' => $out];
		} else {
			// Žiadne zariadenia
			return ['status' => 200, 'message' => "Pre užívateľa s id: " . $userId. " neboli nájdené žiadne zariadenia.", 'data' => null];
		}
	}

	/** 
	 * Pridanie zariadenia
	 *    */
	public function createDevice(iterable|Database\Table\Selection $values, bool $return_as_array = false): Database\Table\ActiveRow|array
	{
		$d = $this->devices()->insert($values);
		if ($return_as_array && $d instanceof Database\Table\ActiveRow) {
			$d = $d->toArray();
		}
		return $d;
	}

	public function getDeviceSimple(int $deviceId): Database\Table\ActiveRow|array
	{
		if (($_device = $this->devices()->get($deviceId)) == null) {
			return ['status' => 404, 'message' => "Požadované zariadenie s id='{$deviceId}' som nenašiel.", 'error_n' => 1, 'device_id' => $deviceId];
		}

		return $_device;
	}

	/**
	 * Zistí, či getDevice()/getDeviceBy() zariadenie našli.
	 * Pri nenájdení vracajú pole ['status' => 404, ...], ktoré je v PHP pravdivé,
	 * preto nestačí kontrola `if (!$device)`. */
	public function isFound(VDevice|array|null $device): bool
	{
		if ($device instanceof VDevice) return true;
		return is_array($device) && ($device['status'] ?? 0) == 200;
	}

	/** Nájdenie zariadenia podľa id */
	public function getDevice(
		int $deviceId,
		bool $with_sensors = false,
		bool $return_as_array = false ): VDevice|array 
	{
		$_device = $this->getDeviceSimple($deviceId);

		return is_array($_device) && $_device['status'] == 404 ? $_device : $this->_deviceInfo($_device, $with_sensors, $return_as_array);
	}

	

	/** Nájdenie zariadenia podľa poľa $by = ['pole'=>'hodnota'] */
  public function getDeviceBy(
		array $by,
		bool $with_sensors = false,
		bool $return_as_array = false): VDevice|array
  {
		if (($_device = $this->devices()->where($by)->limit(1)->fetch()) == null) {
			return ['status' => 404, 'message' => "Hľadané zariadenie som nenašiel.", 'error_n' => 2, 'by' => $by];
		}

    return $this->_deviceInfo($_device, $with_sensors, $return_as_array);
  }

	/**
	 * Vráti info o zariadení v definovanom formáte
	 * @param Database\Table\ActiveRow $device
	 * @param bool $with_sensors
	 * @param bool $return_as_array
	 * @return array{data: array, status: int|Model\VDevice}
	 */
	private function _deviceInfo(
		Database\Table\ActiveRow $device,
		bool $with_sensors = false,
		bool $return_as_array = false
	)	: VDevice|array {
		$d = new VDevice($this->sumdata, $device, true);
		//dumpe($d);
		if ($d->attrs['last_bad_login'] != NULL) {
			if ($d->attrs['last_login'] != NULL) {
				$lastLoginTs = (DateTime::from($d->attrs['last_login']))->getTimestamp();
				$lastErrLoginTs = (DateTime::from($d->attrs['last_bad_login']))->getTimestamp();
				if ($lastErrLoginTs >  $lastLoginTs) {
					$d->problem_mark = true;
				}
			} else {
				$d->problem_mark = true;
			}
		}
		if ($with_sensors) {
			// Pridám zariadenie a k nemu načítam senzory
			// 04.12.2026 (todo_2026-11-28.md, bod 15): devices.monitoring môže byť NULL (predvolená hodnota stĺpca);
			// getDeviceSensors() čaká int → NULL = 0 (monitoring vypnutý, rovnaký význam ako doteraz)
			$sensors = $this->pv_sensors->getDeviceSensors($device->id, (int) ($d->attrs['monitoring'] ?? 0), 'order ASC, id ASC');
			if ( $sensors->count()) {
				foreach ($sensors as $s) {
					$d->addSensor($s, $return_as_array);
				}
			}
		}
		if ($return_as_array) {
			$_d = $d->attrs;
			$_d['problem_mark'] = $d->problem_mark;
			$_d['sensors'] = $d->sensors;
			$d = ['status' => 200, 'data'=> $_d];
		}
		return $d;
	}

	/** Zapíš dobu prevádzky alebo dobu bezporuchovosti vo formáte čísla sekúnd */
	public function setUptime(int $deviceId, int $uptime): void
	{
		if ($deviceId > 0 && $uptime > 0) $this->devices()->get($deviceId)->update(['uptime' => $uptime]);
	}

	public function updateDevice(int $deviceId, array $data): void
	{
		$this->devices()->get($deviceId)->update($data);
	}

	public function badLogin(int $deviceId): void
	{
		$this->devices()->get($deviceId)->update(['last_bad_login' => new DateTime ]);
	}

	public function deleteConfigRequest(int $deviceId): void
	{
		$this->devices()->get($deviceId)->update(['config_data' => NULL]);
	}

	/**
	 * Zmaže zariadenie so všetkými závislými údajmi:
	 * session, prelogin, senzory (cez PV_Sensors::deleteSensor – merania, súhrny, notifikácie, grafy),
	 * notifikácie zariadenia, OTA aktualizácie a bloby.
	 * DB zmeny bežia v jednej transakcii (pri chybe sa nezmení nič, ani passphrase či session);
	 * súbory aktualizácií (www/data) a blobov (data) sa mažú až po úspešnom commite.
	 */
	public function deleteDevice(int $id): void
	{
		$projectDir = dirname(__DIR__, 2);
		$updateFiles = [];
		$blobFiles = [];

		$this->database->transaction(function () use ($id, &$updateFiles, &$blobFiles): void {
			$device = $this->devices()->get($id);
			if ($device === null) {
				throw new Nette\InvalidArgumentException("Zariadenie s id={$id} neexistuje.");
			}

			Logger::log('webapp', Logger::DEBUG,  "Mažem session device {$id}");
			// najprv zmeniť heslo a zmazať session, aby sa už nemohlo prihlásiť
			$device->update(['passphrase' => 'x']);
			$this->pv_sessions->deleteSession($id);
			$this->database->table('prelogin')->where('device_id', $id)->delete();

			Logger::log('webapp', Logger::DEBUG,  "Delete sensors device {$id}");
			$sensorIds = $this->pv_sensors->findBy(['device_id' => $id])->fetchPairs(null, 'id');
			foreach ($sensorIds as $sensorId) {
				$this->pv_sensors->deleteSensor((int) $sensorId);
			}

			// notifikácie zariadenia (cudzí kľúč na devices)
			$this->database->table('notifications')->where('id_devices', $id)->delete();

			Logger::log('webapp', Logger::DEBUG,  "Delete updates and blobs device {$id}");
			$updateFiles = $this->database->table('updates')->where('device_id', $id)->where('filename IS NOT NULL')->fetchPairs(null, 'filename');
			$this->database->table('updates')->where('device_id', $id)->delete();
			$blobFiles = $this->database->table('blobs')->where('device_id', $id)->where('filename IS NOT NULL')->fetchPairs(null, 'filename');
			$this->database->table('blobs')->where('device_id', $id)->delete();

			Logger::log('webapp', Logger::DEBUG,  "Delete device {$id}");
			$this->devices()->where('id', $id)->delete();
		});

		// súbory až po commite – ich zmazanie sa nedá vrátiť
		$this->deleteFiles($projectDir . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data', $updateFiles);
		$this->deleteFiles($projectDir . DIRECTORY_SEPARATOR . 'data', $blobFiles);

		Logger::log('webapp', Logger::DEBUG,  "Delete OK.");
	}

	/** Zmaže súbory z adresára; chýbajúce preskočí, neúspech len zaloguje */
	private function deleteFiles(string $dir, array $fileNames): void
	{
		foreach ($fileNames as $fileName) {
			$file = $dir . DIRECTORY_SEPARATOR . basename((string) $fileName);
			if (is_file($file) && !@unlink($file)) {
				Logger::log('webapp', Logger::WARNING, "Súbor {$file} sa nepodarilo zmazať.");
			}
		}
	}
}
// ------------------------------------  End class PV_Devices

/** 
 * Objekt všetkých zariadení 
 * */
class VDevices
{
	use Nette\SmartObject;

	/** @var array Pole všetkých zariadení */
	public $devices = [];

	public function add(VDevice $device): void
	{
		$id = is_array($device->attrs) ? $device->attrs['id'] : $device->attrs->id;
		$this->devices[$id] = $device;
	}

	public function get(int $id): VDevice
	{
		return $this->devices[$id];
	}

	/** Pridanie zariadenia aj so senzormi */
	public function addWithSensors(
		VDevice $device,
		Database\Table\Selection $sensors,
		bool $return_sensors_as_array = false
	): void {
		$id = is_array($device->attrs) ? $device->attrs['id'] : $device->attrs->id;
		$this->devices[$id] = $device;
		if ( $sensors->count()) {
			foreach ($sensors as $s) {
				$this->devices[$id]->addSensor($s, $return_sensors_as_array);
			}
		}
	}

	public function returnAsArray(): array
	{
		$out = [];
		foreach ($this->devices as $k => $v) {
			$out[$k] = $v->attrs;
			$out[$k]['problem_mark'] = $v->problem_mark;
			$out[$k]['sensors'] = $v->sensors;
		}
		return $out;
	}
}

/** 
 * Objekt jedného zariadenia 
 * */
class VDevice
{
	use Nette\SmartObject;

	public Model\PV_Sumdata $sumdata;

	/** Kompletné data o zariadení */
	public Database\Table\ActiveRow|array|null $attrs;

	/** Príznak problému */
	public bool $problem_mark = false;

	/** Pole senzorov zariadenia */
	public array $sensors = [];

	public function __construct(Model\PV_Sumdata $sumdata, Database\Table\ActiveRow|array|null $attrs = null, bool $return_as_array = false)
	{
		$this->attrs = $return_as_array ? $attrs->toArray() : $attrs;
		if ($return_as_array) {
			$this->attrs['first_login'] = $this->attrs['first_login'] != null ? $this->attrs['first_login']->format('d.m.Y H:i:s') : null;
			$this->attrs['last_login'] = $this->attrs['last_login'] != null ? $this->attrs['last_login']->format('d.m.Y H:i:s') : null;
			$this->attrs['uptime_readable'] = $this->secondsToTime((int)($this->attrs['uptime']/1000));
		}
		$this->sumdata = $sumdata;
	}

	public function addSensor(Database\Table\ActiveRow|array $sensorAttrs, bool $return_as_array = false): void
	{
		$out = [];
		if ($return_as_array) {
			$sumdata = $this->sumdata->getOneDay($sensorAttrs->id, 'rec_date DESC, rec_hour DESC', 24, true);
			$out = $sensorAttrs->toArray();
			$out = [	// Ako náhrada za array_merge
				...$out,
				'value_unit' => $sensorAttrs->value_types->unit,
				'sensor_class' => $sensorAttrs->sensor_classes->desc,
				'last_data_time' => $out['last_data_time'] != null ? $out['last_data_time']->format('d.m.Y H:i:s') : null,
				'warn_noaction_fired' => $out['warn_noaction_fired'] != null ? $out['warn_noaction_fired']->format('d.m.Y H:i:s') : null,
				'sumdata' => $sumdata,
				'sumdata_day' => $this->sumdata->getOneDaySum($sensorAttrs->id)
			];
			
		}
		//dumpe($out, $sensorAttrs);
		$this->sensors[/*$sensorAttrs->id*/] = $return_as_array ? $out : $sensorAttrs;
	}

	private function secondsToTime(int $inputSeconds): string
	{
		$secondsInAMinute = 60;
		$secondsInAnHour = 3600;
		$secondsInADay = 86400;

		// Extract days
		$days = floor($inputSeconds / $secondsInADay);

		// Extract hours
		$hourSeconds = $inputSeconds % $secondsInADay;
		$hours = floor($hourSeconds / $secondsInAnHour);

		// Extract minutes
		$minuteSeconds = $hourSeconds % $secondsInAnHour;
		$minutes = floor($minuteSeconds / $secondsInAMinute);

		// Extract the remaining seconds
		$remainingSeconds = $minuteSeconds % $secondsInAMinute;
		$seconds = ceil($remainingSeconds);

		// Format and return
		$timeParts = [];
		$sections = [
			'd' => (int)$days,
			'hod' => (int)$hours,
			'min' => (int)$minutes,
			'sec' => (int)$seconds,
		];

		foreach ($sections as $name => $value) {
			if ($value > 0) {
				$timeParts[] = $value . ' ' . $name;
			}
		}

		return implode(', ', $timeParts);
	}
}