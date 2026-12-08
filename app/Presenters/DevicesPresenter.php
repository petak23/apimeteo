<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model;
use App\Model\PV_Updates;
use App\Services;
use Nette\Database;
use Nette\Http\FileUpload;
use Nette\Schema\Expect;
use Nette\Utils\DateTime;
use Nette\Utils\Strings;

use function strlen;

/**
 * Prezenter pre pristup k api zariadení.
 * Posledna zmena(last change): 29.10.2026
 *
 * Modul: API
 *
 * @author Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.0.9
 */
class DevicesPresenter extends BasePresenter
{

	// -- DB
	/** @var Model\PV_Devices @inject */
	public $devices;
	/** @var Model\PV_Sensors @inject */
	public $sensors;
	/** @var Model\Measures @inject */
	public $measures;
	/** @var Model\PV_Sumdata @inject */
	public $sumdata;
	/** @var Model\PV_Updates @inject */
	public $updates;

	// 28.11.2026 (todo_2026-11-28.md, bod 14): vlastná vlastnosť namiesto prekrytia BasePresenter::$config (ApiConfig, @inject)
	private Services\Config $appConfig;

	public function __construct(Services\Config $config) {
		$this->appConfig = $config;
	}

	public function actionDefault(): void
	{
		$out = $this->devices->getDevicesUser($this->user->id);

		// data je null, ak užívateľ nemá žiadne zariadenie
		$sensorIds = [];
		foreach ($out['data'] ?? [] as $device) {
			$sensorIds = array_merge($sensorIds, array_column($device['sensors'] ?? [], 'id'));
		}
		// jeden dotaz pre senzory všetkých zariadení
		$minMax = $this->measures->getTodayMinMax($sensorIds);
		foreach ($out['data'] ?? [] as $id => $device) {
			foreach ($device['sensors'] ?? [] as $k => $sensor) {
				$out['data'][$id]['sensors'][$k]['minmax_today'] = $minMax[$sensor['id']] ?? null;
			}
			// passphrase a tokeny sa v zozname nevracajú (len v detaile Devices:device)
			$out['data'][$id] = $this->devices->withoutSecrets($out['data'][$id]);
		}

		$this->sendJson($out);
	}
	/**
	 * Vráti cez sendJson informácie o jednom zariadení
	 * @param int $id Id zariadenia */
	public function actionDevice(int $id = 0): void
	{
		if ($id > 0) {
			$device = $this->devices->getDevice($id, true, true);
			if ($device['status'] == 200) {
				$dd = $device['data'];
				// údaje vrátane dešifrovanej passphrase smie vidieť len vlastník
				$this->requireOwner((int) $dd['user_id'], "zariadeniu #{$id}");
				// názov je "<prefix>:<meno>"; ak prefix chýba, berie sa celý názov
				$arr = Strings::split($dd['name'], '~:~', limit: 2);
				$name_no_prefix = $arr[1] ?? $dd['name'];
				$pp = $this->appConfig->decrypt($dd['passphrase'], $name_no_prefix);
				if (!strlen($pp)) {
					$pp = $this->appConfig->decrypt($dd['passphrase'], $dd['name']);
					if (!strlen($pp)) {
						$device = [
							'status' => 500,
							'message' => "Chybná passphrase, nie je možné dešifrovať údaje zariadenia."
						];
						$this->sendJson($device);
					}
				}
				$lastLoginTs = (DateTime::from($dd['last_login']))->getTimestamp();
				$lastTime = $lastLoginTs;

				foreach ($dd['sensors'] as $sensor) {
					if ($sensor['last_data_time']) {
						$utime = (DateTime::from($sensor['last_data_time']))->getTimestamp();
						if (!$lastTime || ($utime > $lastTime)) {
							$lastTime = $utime;
						}
					}
				}

				$minMax = $this->measures->getTodayMinMax(array_column($dd['sensors'], 'id'));
				foreach ($dd['sensors'] as $k => $sensor) {
					$dd['sensors'][$k]['minmax_today'] = $minMax[$sensor['id']] ?? null;
				}

				$device['data'] = array_merge($dd, [
					'jsonUrl'		=> $this->link('//:Json:data', ['token' => $dd['json_token'], 'id' => $dd['id']]),
					'jsonUrl2'	=> $this->link('//:Json:meteo', ['token' => $dd['json_token'], 'id' => $dd['id'], 'temp' => 'MENO_TEMP_SENZORU', 'rain' => 'MENO_RAIN_SENZORU']),
					// 04.12.2026 (todo_2026-11-28.md, bod 15): bez blob_token sa odkaz do galérie nedá vytvoriť
					// (token je povinný parameter Gallery:show) → null namiesto chyby „Invalid link“
					'blobUrl'		=> $dd['blob_token'] !== null && $dd['blob_token'] !== ''
						? $this->link('//:Gallery:show', ['token' => $dd['blob_token'], 'id' => $dd['id']])
						: null,
					'url'				=> /*$this->link('//:Ra:')*/ $this->template->baseUrl . '/ra',
					'name_no_prefix' => $name_no_prefix,
					'passphrase' => $pp,
					'last_data_time' => $lastTime ? DateTime::from($lastTime)->format('d.m.Y H:i:s') : null,
					'updates' => $this->updates->getOtaUpdates($id, true)
				]);
			}
		} else {
			$device = [
				'status' => 404,
				'message' => "Invalid device Id..."
			];
		}
		$this->sendJson($device);
	}

	/**
	 * Vráti cez sendJson informácie o zariadení s id=1 aj pre
	 * neprihláseného používateľa */
	public function actionDeviceone(): void
	{
		$device = $this->devices->getDevice(Model\PV_Devices::PUBLIC_DEVICE_ID, true, true);
		if ($device['status'] == 200) {
			$dd = $device['data'];
			$se = [];
			$minMax = $this->measures->getTodayMinMax(array_column($dd['sensors'], 'id'));
			foreach ($dd['sensors'] as $sensor) {
				$sumdata = $this->sumdata->getOneDay($sensor['id'], 'rec_date DESC, rec_hour DESC', 24, true);
				//dump($sensor);
				$se[$sensor['id']] = [
					'value_unit' => $sensor['value_unit'],
					'name' =>	$sensor['name'],
					'desc' =>	$sensor['desc'],
					'last_data_time' => $sensor['last_data_time'],
					'last_out_value' => $sensor['last_out_value'],
					'sumdata' => $sumdata,
					'sumdata_day' => $this->sumdata->getOneDaySum($sensor['id']),
					'minmax_today' => $minMax[$sensor['id']] ?? null
				];
			}
			//dumpe($se);
			$out = [
				'status' => $device['status'],
				'message'=> "",
				'data' => [
					'1' => [
						'id'	=> $dd['id'],
						'name' 	=> $dd['name'],
						'desc'	=> $dd['desc'],
						'sensors'	=> $se
						]
				]
			];
		} else {
			$out = $device;
		}

		$this->sendJson($out);
	}

	/** Stĺpce tabuľky devices, ktoré môže užívateľ meniť cez actionEdit */
	private const EDIT_FIELDS = ['name', 'desc', 'passphrase', 'monitoring', 'json_token', 'blob_token', 'config_ver', 'config_data'];

	/**
	 * Vytvorenie (id = 0) alebo úprava zariadenia.
	 * Z formuláru sa berú len polia EDIT_FIELDS; user_id je vždy prihlásený užívateľ.
	 * Prázdna passphrase pri úprave znamená "nemeniť". */
	public function actionEdit(int $id) : void {
		
		// 04.12.2026 (todo_2026-11-28.md, bod 10): validácia cez Nette\Schema namiesto ručných kontrol.
		// name je povinný neprázdny reťazec, ostatné polia EDIT_FIELDS nepovinné skalárne hodnoty alebo null.
		// passphrase zostáva mixed: hodnota, ktorá nie je reťazec, sa ako predtým ignoruje (pozri nižšie).
		// Nepovolené kľúče schéma prepustí a odfiltruje ich array_intersect_key; skipDefaults = chýbajúce polia sa nemenia.
		// Pri chybe rovnaká odpoveď ako predtým (status 404).
		$fields = [
			'name' => Expect::string()->assert(fn(string $s): bool => trim($s) !== '', 'neprázdny názov')->required(),
			'passphrase' => Expect::mixed(),
		];
		foreach (array_diff(self::EDIT_FIELDS, array_keys($fields)) as $field) {
			$fields[$field] = Expect::scalar()->nullable();
		}
		$_post = $this->readJsonBody(Expect::structure($fields)->otherItems()->skipDefaults()->castTo('array'));
		if ($_post === null) {
			$this->sendJson(["status" => 404, "message" => "Nekorektné alebo chýbajúce data z formuláru"]);
		}

		$name = trim($_post['name']);
		$values = array_intersect_key($_post, array_flip(self::EDIT_FIELDS));
		$values['name'] = $this->identityData('prefix') . ":" . $name;
		$values['user_id'] = $this->user->id;

		$passphrase = isset($_post['passphrase']) && is_string($_post['passphrase']) ? $_post['passphrase'] : '';
		if ($passphrase !== '') {
			$values['passphrase'] = $this->appConfig->encrypt($passphrase, $name);
		} else {
			unset($values['passphrase']);
		}

		if ($id) {
			// editácia
			$device = $this->devices->getDeviceSimple($id);
			if (!$device instanceof Database\Table\ActiveRow) {
				$out = ["status" => 404, "message" => "Zariadenie sa nenašlo"];
			} else if ($this->user->id != $device->user_id) {
				Services\Logger::log( 'audit', Services\Logger::ERROR , 
					sprintf("Užívateľ #%s (%s) zkúsil editovať zariadenie #%s patriace užívateľovi #%s", $this->user->id, $this->identityData('email'), $id, $device->user_id));
				$this->user->logout(true);
				$out = ["status" => 500, "message" => "K tomuto zariadeniu nemáte oprávnený prístup!"];
			} else {
				try {
					$this->devices->updateDevice($id, $values);
					$out = ["status" => 200, "message" => "Údaje zariadenia aktualizované."];
				} catch (Database\UniqueConstraintViolationException $e) {
					$out = ["status" => 500, "message" => "Zariadenie s názvom '{$values['name']}' už existuje. Prosím, zvoľte iný názov."];
				}
			}
		} else { // založenie
			if (!isset($values['passphrase'])) {
				$this->sendJson(["status" => 400, "message" => "Pri vytváraní zariadenia je passphrase povinná."]);
			}
			try {
				$new_device = $this->devices->withoutSecrets($this->devices->createDevice( $values , true ));
				$out = ["status" => 200, "message" => "Zariadenie bolo vytvorené.", "device" => $new_device];
			} catch (Database\UniqueConstraintViolationException  $e) {
				$out = ["status" => 500, 
								"message" => "Chyba pri vytváraní zariadenia: 
														 s názvom '".$values["name"]."' už existuje. Prosím, zvoľte iný názov."
							 ];
			} catch (\Exception $e) {
				$out = ["status" => 500, 
								"message" => "Chyba pri vytváraní zariadenia: " . $e->getMessage()
							];
			}
		}
		
		$this->sendJson($out);
	}

	/**
	 * Akcia pre spracovanie OTA aktualizácií zariadení.
	 * @param int $id - id zariadenia
	 * @throws \Nette\Application\AbortException
	 */
	public function actionUpdate(int $id): void
	{
		$request = $this->getHttpRequest();
		$values = $request->getPost();
		if (str_contains((string) $request->getHeader('Content-Type'), 'application/json')) {
			$jsonValues = json_decode(file_get_contents('php://input'), true);
			if (is_array($jsonValues)) {
				$values = $jsonValues;
			}
		}

		$device = $this->devices->getDevice($id);
		//dumpe($device);
		$dataDirectory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data';
		if (!$this->devices->isFound($device)) {
			$out = ["status" => 404, "message" => "Zariadenie sa nenašlo"];
		} else if ($this->user->id != $device->attrs['user_id']) {
			Services\Logger::log(
				'audit',
				Services\Logger::ERROR,
				sprintf("Užívateľ #%s (%s) zkúsil editovať aktualizáciu zariadenia patriace užívateľovi #%s", $this->user->id, $this->identityData('email'), $device->attrs['user_id'])
			);
			$this->user->logout(true);
			$out = ["status" => 500, "message" => "K tomuto zariadeniu nemáte oprávnený prístup!"];
		} else if (isset($values['delete'])) {
			$_d = $this->updates->otaDeleteUpdate($id, (int) $values['update_id'], $dataDirectory);
			$out = $_d == "OK" ? 
				["status" => 200, "message" => "Aktualizácia bola vymazaná."] : 
				["status" => 400, "message" => "Došlo k chybe: " . $_d];
		} else {
			$fromVersion = $values['fromVersion'] ?? null;
			$file = $request->getFile('file');
			if (!is_string($fromVersion) || $fromVersion === '' || strlen($fromVersion) > 200) {
				$out = ["status" => 400, "message" => "Chýba platná hodnota fromVersion."];
			} else if (!$file instanceof FileUpload || !$file->hasFile() || !$file->isOk()) {
				$out = ["status" => 400, "message" => "Súbor nebol úspešne nahraný. Upload error code: " . ($file instanceof FileUpload ? $file->getError() : 'unknown')];
			} else {
				$fileHash = hash_file('sha256', $file->getTemporaryFile());
				if ($fileHash === false) {
					$out = ["status" => 500, "message" => "Nepodarilo sa vypočítať hash nahraného súboru."];
				} else {
					$originalName = $file->getSanitizedName();
					$extension = substr(pathinfo($originalName, PATHINFO_EXTENSION), 0, 32);
					$baseName = pathinfo($originalName, PATHINFO_FILENAME);
					$maxBaseNameLength = 200 - 5 - 1 - ($extension === '' ? 0 : strlen($extension) + 1);
					$baseName = substr($baseName, 0, $maxBaseNameLength);
					$dataDirectory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data';
					do {
						$suffix = substr(bin2hex(random_bytes(3)), 0, 5);
						$filename = $baseName . '-' . $suffix . ($extension === '' ? '' : '.' . $extension);
						$destination = $dataDirectory . DIRECTORY_SEPARATOR . $filename;
					} while (file_exists($destination));

					$file->move($destination);
					try {
						$update = $this->updates->otaUpdateCreate($id, $fromVersion, $fileHash, $filename);
					} catch (\Throwable $e) {
						unlink($destination);
						throw $e;
					}

					if ($update === -1 || $update === null) {
						unlink($destination);
						$out = ["status" => 500, "message" => "Pre dané zariadenie a verziu aktualizácia už existuje."];
					} else {
						$out = ["status" => 200, "message" => "Aktualizácia bola vytvorená.", "data" => $update];
					}
				}
			}
		}

		$this->sendJson($out);
	}

}
