<?php
declare(strict_types=1);
/**
 * Last change 20.12.2026
 * 
 * @github     Forked from petrbrouzda/RatatoskrIoT
 * 
 * @author     Ing. Peter VOJTECH ml.
 * @copyright  Copyright (c) 2021 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.5
 */
namespace App\Presenters;

use App\Model;
use App\Services;
use App\Services\Logger;
use Nette;
use Nette\Database\Reflection\Table as ReflectionTable;
use Nette\Database\Table;
use Nette\Utils\DateTime;
use Nette\Utils\FileSystem;
use Nette\Utils\Finder;
use Nette\Utils\Image;

final class CrontaskPresenter extends BasePresenter
{
	use Nette\SmartObject;

	public const NAME = 'cron';

	/** Doba drzeni beznych logu, dny  */
	public const LOG_RETENTION_BASE = 7;
	/** Doba drzeni audit logu, dny */
	public const LOG_RETENTION_AUDIT = 31;

	/** Kolik radku se nacte z DB pro zacatek zpracovani  */
	public $batchSize = 4000;
	/** Maximalni delka behu jednoho tasku v sekundach */
	public $maxRunTime1 = 40;
	/** Maximalni delka behu jednoho tasku v sekundach */
	public $maxRunTime2 = 15;
	/** Maximalni delka behu jednoho tasku v sekundach */
	public $maxRunTime3 = 25;

	/**
	 * Nutny konec prace
	 */
	public int $endTime = 0;

	public int $startTime = 0;
	public int $processedBatches = 0;
	public int $processedRecords = 0;


	/** @var Services\CrontaskDataSource */
	private $datasource;

	private Services\MailService $mailService;

	// 28.11.2026 (todo_2026-11-28.md, bod 14): odstránená vlastnosť $config (prekrývala BasePresenter::$config typu ApiConfig)
	// a nepoužívaný parameter Services\Config v konštruktore

	/** @var Model\PV_Sensors @inject */
	public $sensors;

	/** @var Model\PV_Notifications @inject */
	public $notifications;

	/** @var Model\Shmu @inject */
	public $shmu;

	// 04.12.2026 (todo_2026-11-28.md, bod 9): exportér sa injektuje cez konštruktor (rozhranie Services\ExportPlugin)
	// namiesto $this->container->getService('exportPlugin'); injektovaný Nette\DI\Container odstránený
	/** Exportér nameraných hodnôt; null = žiadna implementácia nie je zaregistrovaná v config/services.neon */
	private ?Services\ExportPlugin $exporter;

	/**
	 * @param Services\CrontaskDataSource $datasource
	 * @param Services\MailService $mailsv
	 * @param Services\ExportPlugin|null $exporter
	 */
	public function __construct(
		Services\CrontaskDataSource $datasource,
		Services\MailService $mailsv,
		?Services\ExportPlugin $exporter = null
	) {
		$this->datasource = $datasource;
		$this->mailService = $mailsv;
		$this->exporter = $exporter;
	}

	/**
	 * Task spúšťaný každú hodinu; beží maximálne minútu.
	 * 
	 * Provadi akce:
	 * - zkontroluje stav senzoru a nafrontuje pozadavky na notifikacni maily:
	 *      - prekroceni min/max limitu
	 *      - neprichazejici data
	 * - odesle notifikacni maily, pokud nejake jsou
	 * - smaze stare zaznamy v 'prelogin' a pokud jsou, aktualizuje odpovidajici zaznamy v 'devices'
	 * - zpracuje 'measures' 
	 *      - vygeneruje z novych zaznamu hodinova 'sumdata' 
	 *      - vygeneruje ze zmenenych hodinovych 'sumdata' denni 'sumdata'
	 * - projde nove obrazky (bloby s typem 'jpg' a nazvem 'camera' a otaguje ty, co jsou cerne)
	 * 
	 * O 0-tej hodine sa spúšťa task raz denne; beží neobmezene.
	 * 
	 * Denné tasky:
	 * - zmaže odoslané notifikácie z tabuľky notifications (staršie ako 14 dní)
	 * - zmaže staré data
	 *      - measures
	 *      - sumdata
	 *      - bloby (db aj súbory)
	 * - zmaže staré logy
	 */
	public function renderDefault(): void
	{
		
		if (!$this->checkIp()) {
			$this->setView('notvalidip');
			return;
		}

		$this->template->ip_not_allowed = false;
		$this->template->batches = 0;
		$this->template->records = 0;
		$this->template->time = 0;

		$logger = new Logger("cron");
		$resultMsg = "";
		$hourNow = (new DateTime())->format('H');

		try {
			$totalEnde = time() + $this->maxRunTime2  + $this->maxRunTime1;
			$this->startTime = time();
			$this->endTime = time() + $this->maxRunTime1;

			$resultMsg .= $this->checkSensors();
			$resultMsg .= $this->sendNotificationMails($logger);
			
			$resultMsg .= $this->processPrelogin($logger);
			$resultMsg .= $this->processMeasures($logger);

			$this->startTime = time();
			$this->endTime = time() + $this->maxRunTime2;
			$this->processSumdata($logger);

			// Necháme na obrázky zbytok do celkového maxima dĺžky behu
			$this->endTime = time() + $this->maxRunTime3;
			if ($this->endTime >  $totalEnde) {
				$this->endTime = $totalEnde;
			}
			//$this->processImages($logger); // TODO: ešte som nepozrel, či to bude fungovať...
			$resultMsg .= $this->dataSHMU($logger);
			$resultMsg = $resultMsg . "\n✅  Hour {$hourNow} OK\n";
		} catch (\Exception $e) {
			$logger->write(Logger::ERROR,  "ERR: " . get_class($e) . ": " . $e->getMessage());
			$resultMsg = $resultMsg . "\n❌  Hour {$hourNow} ERROR: " . get_class($e) . ": " . $e->getMessage(). "\n";
		}

		if ($hourNow == '00') { // denný tasky spúšťame o 0-tej hodine
			$logger->setContext("daily");
			try {
				$this->notifications->deleteNotifications();
				$this->deleteData($logger);
				$this->deleteLogs($logger);

				$resultMsg = $resultMsg . "\n✅  Daily OK";
				$logger->write(Logger::INFO, "Done.");
			} catch (\Exception $e) {
				Logger::log(self::NAME, Logger::ERROR,  "ERR: " . get_class($e) . ": " . $e->getMessage());
				$resultMsg = $resultMsg . "\n❌  Daily ERROR: " . get_class($e) . ": " . $e->getMessage(). "\n";
			}
			$logger->setContext();
		}

		$this->template->resultMsg = $resultMsg;
	}

	public $maxRunTimeExport = 55;

	/**
	 * Export novych measures do externiho systemu.
	 * Viz popis https://pebrou.wordpress.com/2021/01/19/ratatoskriot-replikace-dat-do-jineho-systemu/
	 * 
	 */
	// TODO - skontrolovať
	public function renderExport()
	{

		if (!$this->checkIp()) {
			$this->setView('notvalidip');
			return;
		}

		$this->template->ip_not_allowed = false;
		$this->template->batches = 0;
		$this->template->records = 0;
		$this->template->time = 0;

		$timeLimit = time() + $this->maxRunTimeExport;

		$logger = new Logger("cron");
		$logger->setContext("exp");

		try {

			$ct = 0;

			$exporter = $this->exporter;
			if ($exporter === null) {
				$logger->write(Logger::WARNING, "Služba '" . Services\ExportPlugin::class . "' nie je nakonfigurovaná, export sa nevykoná.");
				$this->template->result = "Export nie je nakonfigurovaný (chýba služba '" . Services\ExportPlugin::class . "').";
				return;
			}

			while (true) {
				$rows = $this->datasource->getExportData();
				if (count($rows) < 1) {
					break;
				}
				foreach ($rows as $row) {
					$rc = $exporter->exportRecord(
						$row->id,
						$row->data_time,
						$row->server_time,
						$row->value,
						$row->sensor_id,
						$row->sensor_name,
						$row->device_id,
						$row->device_name,
						$row->user_id
					);
					if ($rc == 0) {
						$this->datasource->rowExported($row->id);
						$ct++;
					} else {
						$logger->write(Logger::DEBUG,  "#{$row->id} time={$row->data_time} value={$row->value} sensor={$row->sensor_id}={$row->sensor_name} device={$row->device_id}={$row->device_name} user={$row->user_id}");
						$logger->write(Logger::WARNING, "Chyba exportu #{$rc}.");
						$logger->write(Logger::INFO, "Stopping, {$ct} records done.");
						$this->template->result = "ERROR #{$rc}";
						return;
					}
					if (time() > $timeLimit) {
						// prekrocena maximalni delka behu
						break;
					}
				}
				if (time() > $timeLimit) {
					// prekrocena maximalni delka behu
					break;
				}
			}

			$this->template->result = "OK";
			$logger->write(Logger::INFO, "Done, {$ct} records.");
		} catch (\Exception $e) {
			$logger->write(Logger::ERROR,  "ERR: " . get_class($e) . ": " . $e->getMessage());
			$this->template->result = "ERROR: " . $e->getMessage();
		}
	}

/* ----------------------------------------------------------------- */

	/**
	 * Skontroluje prekročenie min/max limitu.
	 * Vracia LEN polia, ktoré sa majú zmeniť (prázdne pole = nič sa nemení),
	 * aby uloženie jedného alarmu neprepísalo stav druhého.
	 */
	private function checkMinMaxLimits(Table\ActiveRow $sensor, float $value_out): array
	{
		$out = [];
		if ($sensor->warn_max) { // máme strážiť maximum
			$out += $this->checkLimit($sensor, $value_out, 'max');
		}
		if ($sensor->warn_min) { // máme strážiť minimum
			$out += $this->checkLimit($sensor, $value_out, 'min');
		}
		return $out;
	}

	/**
	 * Kontrola jedného limitu (max alebo min) so zapínacou a vypínacou hodnotou (hysterézia).
	 * Stav sa berie z DB (warn_*_fired, warn_*_sent), takže oneskorená notifikácia (warn_*_after)
	 * sa pošle aj pri niektorom z ďalších behov cronu.
	 * @param string $type 'max' alebo 'min'
	 * @return array Zmenené polia senzora
	 */
	private function checkLimit(Table\ActiveRow $sensor, float $value_out, string $type): array
	{
		$out = [];
		$isMax = $type === 'max';
		$label = strtoupper($type);
		$eventType = $isMax ? 1 : 2;

		$limit = $sensor->{"warn_{$type}_val"};
		if ($limit === null) {
			return $out; // limit nie je nastavený
		}
		$limitOff = $sensor->{"warn_{$type}_val_off"} ?? $limit;
		$fired = $sensor->{"warn_{$type}_fired"};
		$sent = (int) $sensor->{"warn_{$type}_sent"};
		$after = (int) $sensor->{"warn_{$type}_after"};
		$text = $sensor->{"warn_{$type}_text"};
		$sign = $isMax ? '>=' : '<=';
		$sensorDesc = "{$sensor->id} [{$sensor->device->name}:{$sensor->name}]";

		$exceeded = $isMax ? $value_out >= $limit : $value_out <= $limit;
		$cleared = $isMax ? $value_out < $limitOff : $value_out > $limitOff;

		if ($exceeded) {
			// začiatok udalosti
			if (!$fired) {
				$fired = $sensor->last_data_time;
				$sent = 0;
				$out["warn_{$type}_fired"] = $fired;
				$out["warn_{$type}_sent"] = 0;
				Logger::log(self::NAME, Logger::INFO, "{$label} reached: {$sensorDesc} {$value_out} {$sign} {$limit}");
			}

			// poslanie notifikácie po uplynutí warn_*_after
			if ($fired && $sent == 0 && time() - DateTime::from($fired)->getTimestamp() > $after) {
				$out["warn_{$type}_sent"] = 1;
				$this->notifications->insert($sensor->device_id, $sensor->device->user_id, $sensor->id, $eventType, $text, $value_out, $fired);
				Logger::log(self::NAME, Logger::INFO, "{$label} notification: {$sensorDesc} {$value_out} {$sign} {$limit} delay={$after} s");
			}
		} else if ($cleared && $fired) {
			// sme späť za vypínacím limitom, ale máme značku alarmu => zmazať
			$out["warn_{$type}_fired"] = null;
			$out["warn_{$type}_sent"] = 0;
			$this->notifications->insert($sensor->device_id, $sensor->device->user_id, $sensor->id, -$eventType, $text, $value_out, $sensor->last_data_time);
			Logger::log(self::NAME, Logger::INFO, "{$label} cleared {$sensorDesc}");
		}

		return $out;
	}

	/**
	 * Skontroluje neaktivitu senzora.
	 * Vracia LEN zmenené pole warn_noaction_fired (prázdne pole = bez zmeny).
	 */
	private function checkLastDataTs(Table\ActiveRow $sensor): array
	{
		$out = [];

		$utime = (DateTime::from($sensor->last_data_time))->getTimestamp();
		if (time() - $utime > $sensor->msg_rate) { // nechodia správy
			if (!$sensor->warn_noaction_fired) { // nemáme to zapísané
				$out['warn_noaction_fired'] = new DateTime();
				$this->notifications->insert($sensor->device_id, $sensor->device->user_id, $sensor->id, 4, "{$sensor->last_data_time}", 0, new DateTime());
				Logger::log(self::NAME,  Logger::INFO,  "Notification NO_DATA: {$sensor->id} [{$sensor->device->name}:{$sensor->name}] ");
			}
		} else { // správy chodia
			if ($sensor->warn_noaction_fired) { // ale máme značku, že nechodia => zmazať
				$out['warn_noaction_fired'] = null;
				$this->notifications->insert($sensor->device_id, $sensor->device->user_id, $sensor->id, -4, "{$sensor->last_data_time}", 0, new DateTime());
				Logger::log(self::NAME,  Logger::INFO,  "Notification NO_DATA cleared {$sensor->id} [{$sensor->device->name}:{$sensor->name}] ");
			}
		}

		return $out;
	}

	/**
	 * Skontroluje stav senzorov a pripraví notifikácie, ak sú niektoré v zlom stave
	 */
	private function checkSensors(): string
	{
		$rows = $this->datasource->getSensors();
		$checked = 0;
		$changed = 0;
		foreach ($rows as $sensor) {
			$checked++;
			$out = [];

			// pozor: hodnota 0 je platná, preto striktné porovnanie s null
			if ($sensor->last_out_value !== null) {
				$out += $this->checkMinMaxLimits($sensor, (float) $sensor->last_out_value);
			}

			if ($sensor->last_data_time && $sensor->device->monitoring) {
				$out += $this->checkLastDataTs($sensor);
			}

			if ($out) {
				$this->sensors->save($sensor->id, $out);
				$changed++;
			}
		}
		return "✅  Checked {$checked} sensors, {$changed} with changed warnings.\n";
	}

	/**
	 * Zpracuje cekajici notifikace
	 */
	private function sendNotificationMails(Logger $logger): string
	{
		// Hodnoty z DB (názvy, popisy, texty varovaní zadáva užívateľ) sa do HTML mailu vkladajú escapované
		$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		$rows = $this->notifications->getNotifications();
		foreach ($rows as $row) {
			$type = abs($row->event_type);
			$prefix = $row->event_type > 0 ? "VAROVANIE: " : "Koniec poplachu: ";
			$eventDesc = match ($type) {
				1 => "Hodnota príliš vysoká",
				2 => "Hodnota príliš nízka",
				4 => "Zo senzora neprichádzajú dáta",
				default => "Udalosť senzora",
			};
			// predmet mailu (čistý text), napr. "VAROVANIE: Hodnota príliš vysoká - PV:meteo:teplota"
			$ps = "{$prefix}{$eventDesc} - {$row->devices->name}:{$row->sensor->name}";
			$psHtml = $h($ps);

			$deviceInfo = "Zariadenie: <b>{$h($row->devices->name)}</b> ({$h($row->devices->desc)})
								<br>Senzor: <b>{$h($row->sensor->name)}</b> ({$h($row->sensor->desc)})";
			if ($type == 4) {
				$text =
					"<p>{$psHtml}</p>
					<p>
						{$deviceInfo}
						<br>Posledné dáta: <b>{$h($row->custom_text)}</b>
						<br>Aktuálny čas: <b>{$h($row->event_ts)}</b>
					</p>
					";
			} else {
				$text =
					"<p>{$psHtml}</p>
					<p><b>{$h($row->custom_text)}</b></p>
					<p>
						Hodnota: <b>{$h($row->out_value)} {$h($row->unit)}</b>
						<br>{$deviceInfo}
						<br>Čas: <b>{$h($row->event_ts)}</b>
					</p>
					";
			}

			$logger->write(Logger::INFO, "Notifikace #{$row->id} '{$ps}' pre {$row->user_main->email}");
			$_host = $this->getHttpRequest()->getRemoteAddress();
			if ($_host !== '127.0.0.1' && $_host !== 'localhost') { // Ak nie je localhost, tak sa posiela mail, inak sa len loguje
				$this->mailService->sendMail(	$row->user_main->email,	$ps, $text);
			}

			$this->notifications->close($row->id);
		}
		return "✅  Poslaných " . count($rows) . " notifikácií.\n";
	}


	/** Adresár open data SHMÚ s aktuálnymi dátami automatických staníc (licencia CC BY 4.0) */
	public const SHMU_DATA_URL = 'https://opendata.shmu.sk/meteorology/climate/now/data/';

	/**
	 * Stiahne aktuálne dáta stanice Gánovce z open data SHMÚ (CC BY 4.0, zdroj: SHMÚ),
	 * uloží najnovší záznam do tabuľky shmu a zmaže záznamy staršie ako rok.
	 * Chyba pri sťahovaní nezastaví ostatné úlohy cronu.
	 */
	private function dataSHMU(Logger $logger): string
	{
		try {
			$deleted = $this->shmu->deleteOld();
			if ($deleted > 0) {
				$logger->write(Logger::INFO, "SHMU: zmazaných {$deleted} záznamov starších ako " . Model\Shmu::RETENTION_DAYS . " dní.");
			}

			$record = $this->fetchShmuRecord(Model\Shmu::STATION_ID);
			if ($record === null) {
				$logger->write(Logger::WARNING, "SHMU: v dátach nie je stanica " . Model\Shmu::STATION_ID . ".");
				return "⚠️  SHMU: stanica " . Model\Shmu::STATION_ID . " sa v dátach nenašla.\n";
			}
			$added = $this->shmu->saveRecord(Model\Shmu::STATION_ID, $record);
			$logger->write(Logger::INFO, "SHMU: záznam {$record['minuta']} (UTC) " . ($added ? "uložený" : "už existuje") . ", zmazaných {$deleted}.");
			return "✅  SHMU: " . ($added ? "uložený" : "už existuje") . " záznam, zmazaných {$deleted} starých.\n";
		} catch (\Exception $e) {
			$logger->write(Logger::ERROR, "SHMU ERR: " . get_class($e) . ": " . $e->getMessage());
			return "❌  SHMU ERROR: " . $e->getMessage() . "\n";
		}
	}

	/**
	 * Stiahne najnovší súbor z open data SHMÚ a vráti najnovší záznam danej stanice (null ak tam nie je).
	 * @return array<string, mixed>|null
	 */
	private function fetchShmuRecord(int $stationId): ?array
	{
		$file = null;
		foreach ([new DateTime(), (new DateTime())->modify('-1 day')] as $day) { // po polnoci môže byť dnešný adresár ešte prázdny
			$dirUrl = self::SHMU_DATA_URL . $day->format('Ymd') . '/';
			$listing = $this->httpGet($dirUrl);
			if (preg_match_all('~href="(aws1min[^"]+\.json)"~', $listing, $m) > 0) {
				$names = $m[1];
				sort($names); // názov obsahuje čas, takže posledný je najnovší
				$file = $dirUrl . end($names);
				break;
			}
		}
		if ($file === null) {
			throw new \RuntimeException('SHMÚ: nenájdený žiadny súbor s dátami.');
		}

		$json = Nette\Utils\Json::decode($this->httpGet($file), forceArrays: true);
		$latest = null;
		foreach ($json['data'] ?? [] as $rec) {
			if ((int) ($rec['ind_kli'] ?? 0) === $stationId && is_string($rec['minuta'] ?? null)
				&& ($latest === null || $rec['minuta'] > $latest['minuta'])) {
				$latest = $rec;
			}
		}
		return $latest;
	}

	private function httpGet(string $url): string
	{
		$context = stream_context_create(['http' => [
			'timeout' => 10,
			'header' => "User-Agent: apimeteo-cron\r\n",
		]]);
		$body = @file_get_contents($url, false, $context);
		if ($body === false) {
			throw new \RuntimeException("Nepodarilo sa stiahnuť {$url}");
		}
		return $body;
	}

	private function shouldExit(): bool
	{
		return (time() > $this->endTime);
	}


	/**
	 * Prejde všetky záznamy za danú hodinu a 
	 * - pre záznamy, kde nie je status=1:
	 *      - nastaví status=1
	 * - spočíta hodinové priemery/sumy a uloží ich do tabuľky, ak to pre daný senzor má robiť
	 */
	private function processSensorHour(int $sensorId, string $date, string $hour, Logger $logger, Table\ActiveRow $data)
	{
		$logger->write(Logger::DEBUG,  "Measures for sensor=$sensorId; $date $hour");

		$min = NULL;
		$min_time = NULL;
		$max = NULL;
		$max_time = NULL;
		$avg = NULL;
		$sum = 0;

		/*$sensor = $this->sensors->getSensor($sensorId);
		if (!$sensor) {
			$logger->write(Logger::ERROR, "Nenájdený senzor {$sensorId}!");
			return;
		}*/
		$sensor_classes = $data->sensor->id_sensor_classes;
		$rows = $this->datasource->getRecordsForSensorHour($sensorId, $date, $hour);
		foreach ($rows as $rec) {
			//D/ Logger::log( self::NAME, Logger::DEBUG,  $rec );

			if ($sensor_classes == 1 || $sensor_classes == 4) {
				// maji se pocitat prumery hodnot
				if ($min === NULL) {
					// prvni zaznam
					$min = $rec->out_value;
					$min_time = $rec->data_time;
					$max = $rec->out_value;
					$max_time = $rec->data_time;
					if ($sensor_classes == 4) {
						$sum = $rec->out_value;
					}
				} else {
					if ($min > $rec->out_value) {
						$min = $rec->out_value;
						$min_time = $rec->data_time;
					}
					if ($max < $rec->out_value) {
						$max = $rec->out_value;
						$max_time = $rec->data_time;
					}
					if ($sensor_classes == 4) {
						$sum += $rec->out_value;
					}
				}
			} else if ($sensor_classes == 3) {
				// ma se pocitat sumarizace hodnot
				$sum += $rec->out_value;
			}

			if ($rec->status == 0) {
				// novy zaznam, musi byt upraven
				$this->datasource->updateMeasure($rec->id);
				$this->processedRecords++;
			}
		}

		// spocten min,max -> udelame si stred (to se tyka jen hodinovych zaznamu, u dennich se pocita jinak!)
		if ($sensor_classes == 1) {
			$avg = ($min + $max) / 2;
		}

		// pokud se nejedna o class 2, kde se nepocitaji sumarizace
		if ($sensor_classes != 2) {
			// vsechny zaznamy zpracovany, je treba vytvorit sumarni zaznam
			$this->datasource->createSummary(
				$sensorId,
				$date,
				$hour,
				$min,
				$min_time,
				$max,
				$max_time,
				$avg,
				$sum,
				1,
				0
			);
		}
	}


	/**
	 * Zpracovava zdrojova data a pocita z nich hodinove sumarizace
	 */
	private function processMeasures(Logger $logger): string
	{
		$records = $this->datasource->getRecordsForProcessing($this->batchSize);

		$currentSensor = false;
		$currentDate = false;
		$currentHour = false;
		
		foreach ($records as $rec) {
			//D/ Logger::log( self::NAME, Logger::DEBUG,  $rec );
			if ($this->shouldExit()) {
				break;
			}

			$dataTime = $rec->data_time;
			if (!$dataTime instanceof \DateTimeInterface) {
				throw new \UnexpectedValueException('Expected data_time to be a DateTime value.');
			}
			$date = $dataTime->format('Y-m-d');
			$hour = $dataTime->format('H');
			if ($currentSensor != $rec->sensor_id || $currentDate != $date || $currentHour != $hour) {
				$currentSensor = $rec->sensor_id;
				$currentDate = $date;
				$currentHour = $hour;

				// zpracujeme danou hodinu a dany senzor 
				$this->processSensorHour($currentSensor, $currentDate, $currentHour, $logger, $rec);
				$this->processedBatches++;
			}
			// vsechny ostatni zaznamy ze stejne hodiny a senzoru v poli preskocime, protoze ty uz jsme zpracovali
		}

		$time = time() - $this->startTime;

		$logger->write(Logger::INFO,  "Measures: done. {$this->processedBatches} batches, {$this->processedRecords} records in {$time} sec");
		return "✅  Measures: done. {$this->processedBatches} batches, {$this->processedRecords} records in {$time} sec.\n";
	}


	/**
	 * Prejde všetky sumarizácie za daný deň a 
	 * - pre záznamy, kde nie je status=1 nastaví status=1
	 * - spočíta priemery a uloží ich do tabuľky
	 */
	private function processSensorSummary(int $sensorId, string $date, Logger $logger)
	{
		$logger->write(Logger::DEBUG,  "Summary for sensor=$sensorId; $date");

		$min = NULL;
		$min_time = NULL;
		$max = NULL;
		$max_time = NULL;
		$avg = NULL;
		$count = 0;
		$sum = 0;

		$val0 = NULL;
		$val6 = NULL;
		$val12 = NULL;
		$val18 = NULL;


		$sensor = $this->sensors->getSensor($sensorId);
		$sensor_classes = $sensor->id_sensor_classes;
		$rows = $this->datasource->getSumsForSensorDay($sensorId, $date);
		foreach ($rows as $rec) {
			//D/ Logger::log( self::NAME, Logger::DEBUG,  (array)$rec );
			//dump($rec);
			$count++;

			//  id	sensor_id	sum_type	rec_date	rec_hour	min_val-min_time	max_val-max_time	avg_val	sum_val	status
			if ($sensor_classes == 1 || $sensor_classes == 4) {
				// maji se pocitat prumery hodnot
				if ($min === NULL) {
					// prvni zaznam
					$min = $rec->min_val;
					$min_time = $rec->min_time;
					$max = $rec->max_val;
					$max_time = $rec->max_time;
					if ($sensor_classes == 4) {
						$sum = $rec->sum_val;
					}
				} else {
					if ($min > $rec->min_val) {
						$min = $rec->min_val;
						$min_time = $rec->min_time;
					}
					if ($max < $rec->max_val) {
						$max = $rec->max_val;
						$max_time = $rec->max_time;
					}
					if ($sensor_classes == 4) {
						$sum += $rec->sum_val;
					}
				}

				if ($rec->rec_hour == 0) {
					$val0 = $rec->avg_val;
				} else if ($rec->rec_hour == 6) {
					$val6 = $rec->avg_val;
				} else if ($rec->rec_hour == 12) {
					$val12 = $rec->avg_val;
				} else if ($rec->rec_hour == 18) {
					$val18 = $rec->avg_val;
				}
			} else if ($sensor_classes == 3) {
				// ma se pocitat sumarizace hodnot
				$sum += $rec->sum_val;
			}

			if ($rec->status == 0) {
				// novy zaznam, musi byt upraven
				$this->datasource->updateSumdata($rec->id);
				$this->processedRecords++;
			}
		}

		// spocist prumer, pokud mame data
		if ($sensor_classes == 1) {
			if ($val0 != NULL && $val6 != NULL && $val12 != NULL && $val18 != NULL) {
				$avg = ($val0 + $val6 + $val12 + $val18) / 4;
			}
		}
		if ($min_time instanceof \DateInterval) {
				$min_time = sprintf(
						'%02d:%02d:%02d',
						$min_time->h + ($min_time->d * 24),
						$min_time->i,
						$min_time->s
				);
		}

		if ($max_time instanceof \DateInterval) {
				$max_time = sprintf(
						'%02d:%02d:%02d',
						$max_time->h + ($max_time->d * 24),
						$max_time->i,
						$max_time->s
				);
		}
		// Všetky záznamy sú spracované, je treba vytvoriť sumárny záznam
		$this->datasource->createSummary(
			$sensorId,
			$date,
			-1,
			$min,
			$min_time,
			$max,
			$max_time,
			$avg,
			$sum,
			2,
			$count
		);

		if ($sensor_classes == 3 || $sensor_classes == 4) {
			// Pre impulzné senzory dá celkovú dennú sumu do sensor['last_out_value']
			$this->datasource->updateSensorValue($sensorId, $sum);
		}
	}

	/**
	 * Spracúvava hodinové sumarizácie a počíta z nich denné sumy
	 */
	private function processSumdata(Logger $logger): void
	{
		$this->processedBatches = 0;
		$this->processedRecords = 0;

		$records = $this->datasource->getSumsForProcessing($this->batchSize);

		$currentSensor = false;
		$currentDate = false;

		foreach ($records as $rec) {

			//D/ Logger::log( self::NAME, Logger::DEBUG, (array)$rec );
			if ($this->shouldExit()) {
				break;
			}

			$date = $rec->rec_date->format('Y-m-d');
			if ($currentSensor != $rec->sensor_id || $currentDate != $date) {
				$currentSensor = $rec->sensor_id;
				$currentDate = $date;

				// Spracujeme danú hodinu a daný senzor 
				$this->processSensorSummary($currentSensor, $currentDate, $logger);

				$this->processedBatches++;
			}
			// Všetky ostatné záznamy z rovnakej hodiny a senzoru v poli preskočíme, pretože tie už sme spracovali
		}

		$this->template->batches = $this->processedBatches;
		$this->template->records = $this->processedRecords;
		$this->template->time = time() - $this->startTime;

		$logger->write(Logger::INFO,  "Summary: done. {$this->processedBatches} batches, {$this->processedRecords} records in {$this->template->time} sec");
	}

	public const RESIZE_X = 150;
	public const RESIZE_Y = 150;
	public const COLOR_THRESHOLD1 = 70;
	public const COLOR_THRESHOLD2 = 150;
	public const COUNT_THRESHOLD = 6;

	/**
	 * 0 = black
	 * 1 = non-black
	 * 2 = black+lamp
	 */
	/*private function testImage(string $filename, Logger $logger)
	{
		$logger->write(Logger::DEBUG, "  $filename");
		$count = 0;

		try {

			$image = Image::fromFile($filename);
			$image->resize(self::RESIZE_X, self::RESIZE_Y, Image::Stretch);

			for ($x = 0; $x < self::RESIZE_X; $x++) {
				for ($y = 0; $y < self::RESIZE_Y; $y++) {
					$rgb = $image->colorAt($x, $y);
					$r = ($rgb >> 16) & 0xFF;
					$g = ($rgb >> 8) & 0xFF;
					$b = $rgb & 0xFF;
					if (
						($r > self::COLOR_THRESHOLD1 || $g > self::COLOR_THRESHOLD1 || $b > self::COLOR_THRESHOLD1)
						&&
						(($r + $g + $b) > self::COLOR_THRESHOLD2)
					) {
						$count++;
						if ($count > self::COUNT_THRESHOLD) {
							$logger->write(Logger::DEBUG, "    at $x,$y : $r,$g,$b");
							return 1;
						}
					}
				}
			}

			if ($count == 0) {
				$logger->write(Logger::DEBUG, "    black");
				return 0;
			} else {
				$logger->write(Logger::DEBUG, "    black+lamp {$count} px");
				return 2;
			}
		} catch (\Nette\Utils\ImageException $e) {
			$logger->write(Logger::ERROR,  "ERR: " . get_class($e) . ": " . $e->getMessage());
			return 1;
		}
	}*/


	/*private function processImages(Logger $logger)
	{
		$ctImages = 0;
		$ctBlack = 0;

		$images = $this->datasource->getImagesForProcessing();
		foreach ($images as $image) {

			if ($this->shouldExit()) {
				break;
			}

			$logger->write(Logger::DEBUG, "img " . $image['id']);
			$file = FileSystem::normalizePath(__DIR__ . "/../../data/" . $image['filename']);
			$out = $this->testImage($file, $logger);
			$ctImages++;
			if ($out == 0) {
				$this->datasource->updateImageAll((int)$image['id'], $image['description'] . ' BLACK');
				$ctBlack++;
			} else if ($out == 1) {
				$this->datasource->updateImageStatus((int)$image['id']);
			} else {
				$this->datasource->updateImageAll((int)$image['id'], $image['description'] . ' BLACK LAMP');
				$ctBlack++;
			}
		}

		$logger->write(Logger::INFO,  "Images: done. $ctImages images, $ctBlack black.");
	}*/


	private function processPrelogin(Logger $logger): string
	{
		$limit = (new DateTime())->modify('-3 min');
		$rows = $this->datasource->getOldPrelogins($limit);
		foreach ($rows as $row) {
			$logger->write(Logger::INFO, "Unused prelogin for dev " . $row['device_id'] . " from IP " . $row['remote_ip']);
			$this->datasource->markDeviceLoginProblem((int)$row['device_id'], (string)$row['started']);
			$this->datasource->deletePrelogin((int)$row['id']);
		}
		return "✅  Prelogin cleanup completed. (" . count($rows) . ") \n";
	}


	private function checkIp(): bool
	{
		$remoteIp = $this->getHttpRequest()->getRemoteAddress();
		foreach ($this->datasource->getCronAllowed() as $ip) {
			if (strcmp($ip, $remoteIp) == 0) {
				$this->template->ip_not_allowed = false;				
				return true;
			}
		}
		Logger::log(self::NAME,  Logger::WARNING,  "Crontask fired from {$remoteIp}, not allowed.");
		$this->template->ip_not_allowed = true;
		$this->template->remote_ip = $remoteIp;
		return false;
	}

	private function deleteData(Logger $logger): void
	{
		$users = $this->datasource->getAllUserSettings();
		foreach ($users as $user) {
			//  id, username, measures_retention, sumdata_retention, blob_retention
			$logger->write(Logger::INFO, "#".$user['id']." ".$user['username']." measures:".$user['measures_retention']." sumdata:".$user['sumdata_retention']." blobs:".$user['blob_retention']);
			// per-uzivatel
			$sensors = $this->datasource->getSensorIdsForUser((int)$user['id']);
			if (count($sensors) > 0) {
				// smazat measures
				if ($user['measures_retention'] > 0) {
					$purgeDate = new DateTime();
					$retention = $user['measures_retention'] + 15;
					$purgeDate->modify("- {$retention} day");
					$ct = $this->datasource->deleteMeasures($sensors, $purgeDate);
					$logger->write(Logger::INFO, "  measures older than {$purgeDate}: {$ct}");
				}

				// smazat sumdata
				if ($user['sumdata_retention'] > 0) {
					$purgeDate = new DateTime();
					$retention = $user['sumdata_retention'] + 15;
					$purgeDate->modify("- {$retention} day");
					$ct = $this->datasource->deleteSumdata($sensors, $purgeDate);
					$logger->write(Logger::INFO, "  sumdata older than {$purgeDate}: {$ct}");
				}
			}

			// mazat blobs + soubory
			if ($user['blob_retention'] > 0) {
				$purgeDate = new DateTime();
				$retention = $user['blob_retention'] + 1;
				$purgeDate->modify("- {$retention} day");
				$blobs = $this->datasource->getBlobsForUser((int)$user['id'], $purgeDate);
				foreach ($blobs as $blob) {
					$logger->write(Logger::INFO, "  blob " . $blob['id'] . "; " . $blob['data_time'] . "; " . $blob['filename']);
					$file = FileSystem::normalizePath(__DIR__ . "/../../data/" . $blob['filename']);
					$logger->write(Logger::INFO, "    " . $file);
					FileSystem::delete($file);
					if (1 != $this->datasource->deleteBlob((int)$blob['id'])) {
						$logger->write(Logger::WARNING, '    nelze smazat z DB?');
					}
				}
			}
		}
	}

	private function deleteLogs(Logger $logger)
	{
		$dir = FileSystem::normalizePath(__DIR__ . "/../../log/");

		$logger->write(Logger::INFO, 'Deleting base logs older than ' . self::LOG_RETENTION_BASE . ' days:');
		foreach (Finder::findFiles('*.txt', '*.html')
			->exclude('audit*')
			->date('<', '- ' . self::LOG_RETENTION_BASE . ' days')
			->in($dir)
			as $key => $file) {
			$logger->write(Logger::DEBUG, "  {$file->getPathname()}");
			FileSystem::delete($file->getPathname());
		}

		$logger->write(Logger::INFO, 'Deleting audit logs older than ' . self::LOG_RETENTION_AUDIT . ' days:');
		foreach (Finder::findFiles('audit*.txt')
			->date('<', '- ' . self::LOG_RETENTION_AUDIT . ' days')
			->in($dir)
			as $key => $file) {
			$logger->write(Logger::DEBUG, "  {$file->getPathname()}");
			FileSystem::delete($file->getPathname());
		}

		$logger->write(Logger::INFO, 'Logs done.');
	}
}