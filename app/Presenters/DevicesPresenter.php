<?php

namespace App\Presenters;

use App\Model;
use App\Model\PV_Updates;
use App\Services;
use Nette\Database;
use Nette\Http\FileUpload;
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

	/** @var Services\Config */
	public $config;

	public function __construct(Services\Config $config) {
		$this->config = $config;
	}

	public function actionDefault(): void
	{
		$this->sendJson($this->devices->getDevicesUser($this->user->id));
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
				$arr = Strings::split($dd['name'], '~:~');
				$name_no_prefix = $arr[1];
				$pp = $this->config->decrypt($dd['passphrase'], $name_no_prefix);
				if (!strlen($pp)) {
					$pp = $this->config->decrypt($dd['passphrase'], $dd['name']);
					if (!strlen($pp)) {
						$device = [
							'status' => 500,
							'message' => "Chybná passphrase, nie je možné dešifrovať údaje zariadenia."
						];
						$this->sendJson($device);
						return;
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

				$device['data'] = array_merge($dd, [
					'jsonUrl'		=> $this->link('//:Json:data', ['token' => $dd['json_token'], 'id' => $dd['id']]),
					'jsonUrl2'	=> $this->link('//:Json:meteo', ['token' => $dd['json_token'], 'id' => $dd['id'], 'temp' => 'MENO_TEMP_SENZORU', 'rain' => 'MENO_RAIN_SENZORU']),
					'blobUrl'		=> $this->link('//:Gallery:show', ['token' => $dd['blob_token'], 'id' => $dd['id']]),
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
		$device = $this->devices->getDevice(1, true, true);
		if ($device['status'] == 200) {
			$dd = $device['data'];
			$se = [];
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
					'sumdata_day' => $this->sumdata->getOneDaySum($sensor['id'])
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

	public function actionEdit(int $id) : void {
		
		$_post = json_decode(file_get_contents("php://input"), true);
		
		if ($_post == null) {
			$out = ["status" => 404, "message" => "Nekorektné alebo chýbajúce data z formuláru"];
		} else {
			$values = $_post;
			$values['name'] = $this->user->getIdentity()->prefix.":".$_post['name'];
			$values['user_id'] = $this->user->id;
			$values['passphrase'] = $this->config->encrypt( $_post['passphrase'], $_post['name'] );
			//dumpe($values, $_post, $id);
			if( $id ) {
				// editace
				$device = $this->devices->getDevice( $id );
				//dumpe($device);
				if (!$device) {
					$out = ["status" => 404, "message" => "Zariadenie sa nenašlo"];
				} else if( $this->user->id != $device->attrs->user_id ) {
					Services\Logger::log( 'audit', Services\Logger::ERROR , 
						sprintf("Užívateľ #%s (%s) zkúsil editovať zariadenie patriace užívateľovi #%s", $this->user->id, $this->user->getIdentity()->email, $device->user_id));
					$this->user->logout(true);
					$out = ["status" => 500, "message" => "K tomuto zariadeniu nemáte oprávnený prístup!"];
				} else {
					
					$up = $device->attrs->update( $values );
					//$up = $this->devices->getDeviceSimple($id)->update( $values );
					$out = ["status" => 200, "message" => "Údaje zariadenia aktualizované."];
					//dumpe($out);
				}
			} else { // zalozeni
				try {
					$new_device = $this->devices->createDevice( $values , true );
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
		if (!$device) {
			$out = ["status" => 404, "message" => "Zariadenie sa nenašlo"];
		} else if ($this->user->id != $device->attrs['user_id']) {
			Services\Logger::log(
				'audit',
				Services\Logger::ERROR,
				sprintf("Užívateľ #%s (%s) zkúsil editovať aktualizáciu zariadenia patriace užívateľovi #%s", $this->user->id, $this->user->getIdentity()->email, $device->attrs['user_id'])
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
