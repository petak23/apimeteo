<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model;
use App\Services;
use App\Services\Logger;
use Nette\Application\AbortException;
use Nette\Application\Responses;
use Nette\Http;
use Nette\Utils;
use Nette\Utils\Random;
use Nette\Utils\Strings;
use Throwable;
use Tracy\Debugger;

use function is_array, strlen;

/**
 * Presenter pre komunikáciu api s perifériami.
 * Posledná zmena(last change): 07.10.2026
 *
 * Modul: API
 *
 * @author Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2025 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.0.5
 */
class CommPresenter extends BasePresenter
{
	/** @var Services\MsgProcessor @inject */
	public $msgProcessor;
	
	// -- DB
	/** @var Model\PV_Sessions @inject */
	public $pv_sessions;
	/** @var Model\PV_Devices @inject */
	public $pv_devices;
	/** @var Model\PV_Updates @inject */
	public $updates;

	public function actionDefault() : void 
	{
		$httpRequest = $this->getHttpRequest();

		$postMessage = $httpRequest->getRawBody(); // Ulož príchodziu správu

		try {
			$json_msg = Utils\Json::decode($postMessage, forceArrays: true);
		} catch (Utils\JsonException $e) {
			$json_msg = null;
		}

		$this->sendJson(['status' => 200, 'message' => 'Testovacia akcia.', 'data' => $json_msg]);		
	}

	/**
	 * Formát data správy:
	 *      {
	 *          "device_name": "<názov zariadenia>",
	 *          "login_time": "<dátum a čas prihlásenia>",
	 *          "appname": "<názov aplikácie>",
	 *          "payload_hash": "<SHA256 z device_name + masterPassword + login_time + appname>"
	 *      }
	 * Result:
	 *      OK - 'status' => 200, 'device_id' => <device_id>, 'session_id' => <session_id>, 'session_hash' => <session_hash>
	 *      Error - 'status' => 400, 'message' => <error message>
	*/
	public function actionLogin() : void {
		Debugger::enable( Debugger::Production );
		$logger = new Logger( 'pv-conn' );

		try {
				
			$httpRequest = $this->getHttpRequest();

			$remoteIp = $httpRequest->getRemoteAddress(); 
			$logger->setContext("D");

			$postMessage = $httpRequest->getRawBody(); // Ulož príchodziu správu zisti jej veľkosť a zaloguj
			$postSize = strlen( $postMessage );
			$logger->write( Logger::INFO, "data+ {$postSize}b {$remoteIp}");
			$logger->write( Logger::INFO, "[{$postMessage}]" );

			try {
				$json_msg = Utils\Json::decode($postMessage, forceArrays: true);
				$logger->write( Logger::INFO, "JSON decoded.");
			} catch (Utils\JsonException $e) {
				throw new \Exception("Bad request (1). Incorect JSON format of incoming data!!!");
			}

			$device = $this->pv_devices->getDeviceBy(['name' => $json_msg["device_name"]],FALSE, true);
			if (is_array($device) && isset($device["status"]) && $device["status"] == 404) {
				$logger->write( Logger::INFO, "postMessage: {$postMessage}" );
				throw new \Exception("Device with name: >{$json_msg['device_name']}< not found!");
			} else {
				$logger->write( Logger::INFO, "Device found ID: {$device["data"]['id']} with device_name: {$device['data']['name']}" );
			}

			$control_hash = hash('sha256', $json_msg["device_name"] . $this->config->getConfig('masterPassword') . ($json_msg["login_time"] ?? '') . ($json_msg["appname"] ?? ''));
			$comm_key = $json_msg["comm_key"] ?? '';
			if (!is_string($comm_key) || !hash_equals($control_hash, $comm_key)) {
				// Očakávaný hash sa nesmie dostať ku klientovi ani do logu
				throw new \Exception("Not valid sha256 of message!");
			}

			// app_name aktualizujem až po overení podpisu
			if (($json_msg["appname"] ?? null) !== $device['data']['app_name']) {
				$app_name = ($json_msg["appname"] ?? 'unknown') . date(', Y-m-d');
				$this->pv_devices->updateDevice($device['data']['id'], ['app_name' => $app_name]);
				$logger->write( Logger::INFO, "Device app_name updated to: {$app_name}" );
			}

			// zalozit session
			$sessionHash = Random::generate(8, '0-9A-Za-z');
			$sessionId = $this->pv_sessions->createLoginSession( $device['data']['id'], $sessionHash, $control_hash,	$remoteIp );
			$this->pv_devices->updateDevice($device['data']['id'], ['last_login' => new \DateTime, 'last_ip' => $remoteIp]);

		} catch (\Exception $e) {
			$logger->write( Logger::ERROR,  "ERR(comm-login-main): " . get_class($e) . ": " . $e->getMessage() );
			
			$httpResponse = $this->getHttpResponse();
			$httpResponse->setCode(Http\IResponse::S400_BadRequest );
			$this->sendJson(['status' => 400, 'message' => "ERR {$e->getMessage()}"]);
		}

		$logger->write( Logger::INFO, "login-OK D:{$device['data']['id']} S:{$sessionId}" );
		$this->sendJson(['status' => 200, 'device_id' => $device['data']['id'], 'session_id' => $sessionId, 'session_hash' => $sessionHash]);
	}

	/**
	 * Formát data správy:
	 *      {
	 *          "session_id": "<id session>",
	 *          "session_hash": "<hash session>",
	 *          "last_measure": "<dátum a čas odoslania>",
	 *          "data_length": <dĺžka dát>,
	 *          // "data_message": "<last_measure>;<data_length>;<data_string>",
	 *          "payload_hash": "<SHA256 z data_message>"
	 *      }
	 * Result:
	 *      200 - OK
	 *      400 - other error
	 * 
	 * [{
	 * "sensors":[{
	 * 		"id":"te",
	 * 		"value":"22.35 °C",
	 * 		"raw_value":"22.35",
	 * 		"id_sensor_classes":1,
	 * 		"id_value_types":1,
	 * 		"preprocess_factor":null,
	 * 		//"warning":"success"
	 * 		
	 * 		verzia 2
	 * 		"<id>":"<raw_value>;<id_device_classes>;<id_value_types>;<preprocess_factor>"
	 * 		...
	 * 	}, ... ],
	 * 	"last_measure":"25.11.2025 11:41:00",
	 * 	"priority":1,
	 * 	"data_length":5,
	 * 	// "data_message": ";5;:::::xxxxxxxxx",
	 * 	"payload_hash":"e6c2117a5593b89ba3f2a0573f644693e43a1ad86c85b5e4de4c6bb3ac42237d",
	 * 	"session_id":887,
	 * 	"session_hash":"6UN7lOmD",
	 * 	"rssi":-61,
	 * 	"uptime":"71456128",
	 * 	"appname":"MeteoZahradka v.1.1.3 (24.11.2025)",
	 * 	"device_name":"PV:meteozahradka"}]
	 * 
	*/

	public function actionDatajson(): void
	{
		Debugger::enable( Debugger::Production );
		$logger = new Logger( 'pv-conn' );

		try {
				
			$httpRequest = $this->getHttpRequest();

			$remoteIp = $httpRequest->getRemoteAddress(); 
			$logger->setContext("D");

			$postMessage = $httpRequest->getRawBody(); // Ulož príchodziu správu zisti jej veľkosť a zaloguj
			$postSize = strlen( $postMessage );
			$logger->write( Logger::INFO, "Begin of Datajson: data+ {$postSize}b {$remoteIp}");
			//$logger->write( Logger::INFO, $postMessage);
			try { // Dekóduj do json-u
				$json_msg = Utils\Json::decode($postMessage, forceArrays: true);
			} catch (Utils\JsonException $e) {
				throw new \Exception("[CommPresenter:actionDatajson] Bad request (1). Incorrect JSON format of incoming data!!!");
			}
			
			if( !isset($json_msg["session_id"]) || 
					!isset($json_msg["session_hash"]) || 
					Strings::length( (string) $json_msg["session_hash"] ) == 0
				) {
				throw new \Exception("[CommPresenter:actionDatajson] Empty session ID.");
			}

			// 04.12.2026 (todo_2026-11-28.md, bod 7): pri strict_types explicitné pretypovanie hodnôt z JSON zariadenia
			// (predtým ich PHP pretypovalo samo, napr. session_id poslané ako reťazec "887")
			$sessionDevice = $this->pv_sessions->checkSessionPV( (int) $json_msg["session_id"], (string) $json_msg["session_hash"] ); // Over session id voči session hash
			$logger->setContext("D;D:{$sessionDevice->device_id}");
			$data_string = json_encode([
				"sensors" => $json_msg["sensors"],
				"last_measure" => $json_msg["last_measure"],
				"priority" => $json_msg["priority"]
			]);
			
			$str_message = (string)$json_msg["data_length"] .";".$data_string . $this->config->getConfig('masterPassword');

			$control_hash = hash('sha256', $str_message);

			$payload_hash = $json_msg["payload_hash"] ?? '';
			if (!is_string($payload_hash) || !hash_equals($control_hash, $payload_hash)) {
				// Očakávaný hash ani str_message (obsahuje masterPassword) sa nesmú dostať ku klientovi ani do logu
				$logger->write( Logger::ERROR,  "[CommPresenter:actionDatajson] ERR: Not valid sha256 of message! Given: " . (is_string($payload_hash) ? $payload_hash : gettype($payload_hash)) );
				$logger->write( Logger::ERROR,  "[CommPresenter:actionDatajson] ERR: data_string: {$data_string}" );
				throw new \Exception("Not valid sha256 of message!");
			}
			//$logger->write( Logger::INFO,  "CommPresenter:str_message: {$str_message}");

			if( strlen($data_string) !== (int)$json_msg["data_length"]  ) {
				$logger->write( Logger::ERROR,  "[CommPresenter:actionDatajson] ERR: Incorrect data length!: expected: " . strlen($data_string) . ", given: " . $json_msg["data_length"] );
				$logger->write( Logger::ERROR,  "[CommPresenter:actionDatajson] ERR: data_string: {$data_string}" );
				throw new \Exception("Incorrect data length!: expected: " . strlen($data_string) . ", given: " . $json_msg["data_length"]);
			}
			
			// 04.12.2026 (todo_2026-11-28.md, bod 7): kľúč "log" je nepovinný – strlen(null) by pri strict_types
			// vyhodil TypeError a celá správa s dátami by skončila chybou 400
			$deviceLog = $json_msg["log"] ?? '';
			if (is_scalar($deviceLog) && (string) $deviceLog !== '') { // Ak mi prichádza nejaká správa na zalogovanie tak to urob.
				$logger->write(Logger::INFO, (string) $deviceLog);
			}

			$_data = [
				"last_measure"	=> $json_msg["last_measure"], // dátum a čas odoslania
				"sensors" 	=> $json_msg["sensors"], // data senzorov
				"uptime" 		=> $json_msg["uptime"],	// uptime zariadenia
			];
			$this->msgProcessor->process_pv( $sessionDevice, $_data, $remoteIp, $logger );  
			
			$logger->write( Logger::INFO, "OK");

			$out = ["status" => 200, "message" => "OK"];

			if ($_oa = $this->updates->getActiveOtaUpdate($sessionDevice->device_id, true)) {
				$logger->write( Logger::INFO,  "[CommPresenter:actionDatajson] OTA update available for device_id: {$sessionDevice->device_id}, update_id: {$_oa['id']}, filename: {$_oa['filename']}" );
				$out['ota_update'] = $_oa['id'];
			}

			$this->sendJson($out);
				
		} catch (AbortException $e) {
			// 28.11.2026 (todo_2026-11-28.md, bod 14): samostatný catch namiesto `instanceof` v catch (Throwable) – pravidlo nette.rethrowException
			throw $e;
		} catch (Throwable $e) {
			$logger->write( Logger::ERROR,  "[CommPresenter:actionDatajson] ERR: " . get_class($e) . "(".$e->getCode()."): " . $e->getMessage() );
			
			$httpResponse = $this->getHttpResponse();
			// Kód výnimky nemusí byť HTTP kód (napr. PDOException má SQLSTATE ako '23000') – použijeme ho len ak je platný 4xx/5xx
			$code = $e->getCode();
			$httpCode = (is_int($code) && $code >= 400 && $code <= 599) ? $code : Http\IResponse::S400_BadRequest;
			$httpResponse->setCode($httpCode);
			$this->sendJson(['status' => $httpCode, 'message' => "[CommPresenter:actionDatajson] ERR {$e->getMessage()}"]);
		}
	}

	/**
	 * Cesta k súboru aktualizácie. DevicesPresenter::actionUpdate ukladá súbor do www/data
	 * pod menom uloženým v updates.filename; starý formát {device_id}_{update_id}.bin je len záloha. */
	private function getUpdateFilename(\Nette\Database\Table\ActiveRow $update): string
	{
		$dataDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR;
		if (!empty($update->filename)) {
			return $dataDir . basename($update->filename);
		}
		return $dataDir . "{$update->device_id}_{$update->id}.bin";
	}

	public function actionUpdate(int $id)
	{
		Debugger::enable( Debugger::Production );
		$logger = new Logger( 'pv-conn' );

		try {
			$httpRequest = $this->getHttpRequest();
			$remoteIp = $httpRequest->getRemoteAddress();
			$logger->setContext("U;{$remoteIp}");

			$postSize = strlen($httpRequest->getRawBody());
			$logger->write(Logger::INFO, "update+ id:{$id}");

			// Overenie hlavičky x-ra-1 = "<session_id>:<session_hash>" (hodnoty z comm/login).
			// Overuje sa ešte pred hľadaním aktualizácie, aby sa nedalo zisťovať, ktoré id existujú.
			$hdr = trim((string) $httpRequest->getHeader('x-ra-1'));
			if (!preg_match('/^(\d+):(\S+)$/', $hdr, $m)) {
				$logger->write(Logger::ERROR, "Chýba alebo je chybná hlavička x-ra-1");
				throw new \App\Exceptions\NoSessionException("Auth err 1.");
			}
			// vyhodí NoSessionException, ak session neexistuje, nesedí hash alebo vypršala
			$session = $this->pv_sessions->checkSessionPV((int) $m[1], $m[2]);

			$update = $this->updates->getUpdateById($id);
			if ($update === null || (int) $update->device_id !== (int) $session->device_id) {
				// aktualizácia neexistuje alebo patrí inému zariadeniu – pre klienta rovnaká odpoveď
				$logger->write(Logger::ERROR, "Session #{$session->id} zariadenia D:{$session->device_id} žiada update {$id}, ktorý neexistuje alebo mu nepatrí");
				throw new \App\Exceptions\NoSessionException("Auth err 2.");
			}
			$logger->setContext("U;{$remoteIp};D:{$update->device_id};U:{$update->id}");

			$file = $this->getUpdateFilename($update);
			if (!file_exists($file)) {
				$logger->write(Logger::ERROR, "soubor {$file} nenalezen");
				throw new \Exception("Soubor neexistuje");
			}
			$rsp = new Responses\FileResponse($file, 'update.bin', 'application/octet-stream', FALSE);

			// hlavička so SHA256 súboru ako hex reťazec (64 znakov) – binárna hodnota by mohla
			// obsahovať \r, \n alebo \0, ktoré PHP v hlavičke odmietne
			$httpResponse = $this->getHttpResponse();
			$httpResponse->setHeader('x-ra-1', strtolower((string) $update->fileHash));

			$logger->write(Logger::INFO, "OK");

			//TODO nastavit u update stazeno=aktualni cas
			$this->updates->setUpdateTime($id);

			$this->sendResponse($rsp);
		} catch (AbortException $e) {
			throw $e;
		} catch (\App\Exceptions\NoSessionException $e) {

			$logger->write(Logger::ERROR,  "ERR_01(fu:actionUpdate): " . get_class($e) . ": " . $e->getMessage());

			$httpResponse = $this->getHttpResponse();
			$httpResponse->setCode(Http\IResponse::S403_Forbidden);
			$httpResponse->setContentType('text/plain', 'UTF-8');
			$response = new Responses\TextResponse("ERR {$e->getMessage()}");
			$this->sendResponse($response);
		} catch (\Exception $e) {

			//TODO: zapsat chybu do tabulky chyb

			$logger->write(Logger::ERROR,  "ERR: " . get_class($e) . ": " . $e->getMessage());

			$httpResponse = $this->getHttpResponse();
			$httpResponse->setCode(Http\IResponse::S400_BadRequest);
			$httpResponse->setContentType('text/plain', 'UTF-8');
			$response = new Responses\TextResponse("ERR {$e->getMessage()}");
			$this->sendResponse($response);
		}
	}
}
