<?php

namespace App\Presenters;

use App\Model;
use App\Services;
use Nette\Database;
use function sprintf, intval;

/**
 * Prezenter pre pristup k api senzorov.
 * Posledna zmena(last change): 29.10.2026
 *
 * Modul: API
 *
 * @author Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.1.1
 */
class SensorsPresenter extends BasePresenter
{

	// -- DB
	/** @var Model\PV_Devices @inject */
	public $devices;
	/** @var Model\PV_Sensors @inject */
	public $sensors;
	/** @var Model\Measures @inject */
	public $measures;

	// 28.11.2026 (todo_2026-11-28.md, bod 14): vlastná vlastnosť namiesto prekrytia BasePresenter::$config (ApiConfig, @inject)
	private Services\Config $appConfig;

	private Services\ChartDataSource $datasource;

	public function __construct(Services\Config $config, Services\ChartDataSource $datasource) {
		$this->appConfig = $config;
		$this->datasource = $datasource;
	}

	/** Vráti zoznam senzorov pre dané zariadenie */
	public function actionSensors(int $id): void
	{
		$d = $this->devices->getDevice($id, true, true);
		if ($this->devices->isFound($d)) {
			$this->requireOwner((int) $d['data']['user_id'], "zariadeniu #{$id}");
		}
		$this->sendJson($d);
	}

	public function actionSensor(int $id): void
	{
		$sensor = $this->sensors->getAndCheckSensorAccess($id);
		$this->sendJson($sensor);
	}

	/** Posledné merania senzora – len pre vlastníka */
	public function actionMeasures(int $id): void
	{
		$access = $this->sensors->getAndCheckSensorAccess($id);
		if ($access['status'] != 200) {
			$this->sendJson($access);
		}
		$this->sendJson($this->measures->getMeasures($id));
	}

	/**
	 * Posledné meranie senzora – pre vlastníka; senzory verejného zariadenia
	 * (PV_Devices::PUBLIC_DEVICE_ID, rovnako ako Devices:deviceone) aj bez prihlásenia. */
	public function actionMeasureslast(int $id): void
	{
		$sensor = $this->sensors->getSensor($id);
		if ($sensor === null || $sensor->device_id != Model\PV_Devices::PUBLIC_DEVICE_ID) {
			$access = $this->sensors->getAndCheckSensorAccess($id);
			if ($access['status'] != 200) {
				$this->sendJson($access);
			}
		}
		$this->sendJson($this->measures->getLastMeasure($id));
	}

	/**
	 * Používa sa len na vykreslenie automaticky pripraveného grafu volaného z detailu zariadenia.
	 */
	private function getViewSourceId(int $id_sensor_classes, int $lenDays): int
	{
		if ($id_sensor_classes == 1) {
			// CONTINUOUS_MINMAXAVG
			$vsId = 1; // Automatická data
		} else if ($id_sensor_classes == 2) {
			// CONTINUOUS
			$vsId = 5; // Detailní data
		} else {
			// IMPULSE_SUM
			if ($lenDays > 30) {
				$vsId = 6;  // denni suma
			} else {
				$vsId = 7;  // hodinova suma
			}
		}
		return $vsId;
	}

	/**
	 * Vykresľovanie štatistík pre senzor - volané z administrácie, autentizovaný používateľ.
	 */
	public function actionSensorstat(
		int $id,
		string $dateFrom = '',
		int $lenDays = 7,
		?int $altYear = null,
		string $plus = "",
		string $minus = "",
		string $altplus = "",
		string $altminus = "",
		string $current = "",
		string $currentweek = "",
		string $currentmonth = "",
		string $currentyear = "",
		string $plusMon = "",
		string $minusMon = "",
		string $plusYear = "",
		string $minusYear = "",
		string $currentday = ""
	) {

		$sensor_data = $this->sensors->getAndCheckSensorAccess($id);
		if ($sensor_data['status'] != 200) {
			$this->sendJson($sensor_data);
		}
		$sensor = $sensor_data['sensor'];

		$params = new Model\ChartParameters(
			$dateFrom,
			$lenDays,
			$altYear,
			$plus,
			$minus,
			$altplus,
			$altminus,
			$current,
			$currentweek,
			$currentmonth,
			$currentyear,
			$plusMon,
			$minusMon,
			$plusYear,
			$minusYear,
			$currentday,

			$this->appConfig->minYear
		);
		//dumpe($params);

		$params->allowCompare();
		
		$chart = new Model\Chart(null);
		
		
		$device = [
			'name' => $sensor['dev_name'],
			'desc' => $sensor['dev_desc']
		];
		
		$my_devices[$sensor['device_id']] = $device;

		$out = [
			'status' => 200,
			'allowCompare' => TRUE,
			'id' => $id,
			'dateFrom' => $params->dateTimeFrom->format('Y-m-d'),
			'lenDays' => $params->lenDays,
			'altYear' => $params->altYear,
			
			'chW' => $chart->width(),
			'chH' => $chart->height(),
			// šírka stĺpca pre vykreslenie - obrázok + malá rezerva
			'maxW' => $chart->width() + 85,

			'sensor' => $sensor,

			'source1' => true,
			'isKompozit' => false,

			'isChart' => true,

			'measureStats' => $this->datasource->getMeasuresStats($id),
			'sumdataStats' => $this->datasource->getSumdataStats($id),
			'sumdataCount' => $this->datasource->getSumdataCount($id),

			'devices' => $my_devices,
			'years' => $params->getAltYearsList(),
		];

		$viewSource = $this->datasource->getViewSource($this->getViewSourceId($sensor['id_sensor_classes'], $params->lenDays));
		
		$outView = [];
		$vi = [
			'sensor_ids' => $id,
			'axis' => 1,
			'name' => $sensor['desc'],
			'sensor_name' => $sensor['dev_name'] . ':' . $sensor['name'],
			'unit' => $sensor['unit'],
			'source_desc' => $viewSource['short_desc'],
			'color' => (new Model\Color(255, 0, 0))->getHtmlColor(),
			'date' => $params->dateTimeFrom->format('d.m.Y'),
			'nr' => 1
		];
		$outView[] = $vi;
		$out['items'] = $outView;
		$out['name'] = $vi['sensor_name'];
		$out['desc'] = $vi['name'];

		//$this->populateChartMenu($id, $sensor->name, 100, $sensor->device_id, $sensor->dev_name);


		if ($sensor['id_sensor_classes'] == 3) {
			// len pre impulzné senzory - vytiahneme mesačné sumy
			$rs = $this->datasource->getMonthSummaryImp($id);
			$mesicniSumarizace = [];

			foreach ($rs as $row) {
				$rok = substr($row->datum_mesic, 0, 4);
				$mesic = intval(substr($row->datum_mesic, 5, 2));
				$mesicniSumarizace[$rok][$mesic] = $row->suma;
				$prev = isset($mesicniSumarizace[$rok]['celkem']) ? $mesicniSumarizace[$rok]['celkem'] : 0;

				$mesicniSumarizace[$rok]['celkem'] = $prev + $row->suma;
			}
			$out['mesicniSumarizace'] = $mesicniSumarizace;
		} else if ($sensor['id_sensor_classes'] == 1) {
			// len pre spojité senzory - vytiahneme mesačné min/max/avg
			$rs = $this->datasource->getMonthSummaryCont($id);
			$mesicniSumarizace = [];
			foreach ($rs as $row) {
				$rok = substr($row->datum_mesic, 0, 4);
				$mesic = intval(substr($row->datum_mesic, 5, 2));
				$mesicniSumarizace[$rok][$mesic]['min'] = $row->min_val;
				$mesicniSumarizace[$rok][$mesic]['max'] = $row->max_val;
				$mesicniSumarizace[$rok][$mesic]['avg'] = $row->avg_val;
			}
			$out['mesicniSumarizace'] = $mesicniSumarizace;
		}

		$this->sendJson($out);
	}



	/**
	 * Úprava/vytvorenie zariadenia – ponechané kvôli spätnej kompatibilite URL,
	 * logika je len v DevicesPresenter::actionEdit (telo požiadavky ostáva dostupné aj po forward). */
	public function actionEdit(int $id) : void {
		$this->forward('Devices:edit', ['id' => $id]);
	}

	public function actionSensoredit(int $id) : void {
		
		$_post = json_decode(file_get_contents("php://input"), true);
		
		if ($_post == null) {
			$out = ["status" => 404, "message" => "Nekorektné alebo chýbajúce data z formuláru"];
		} else {
			$values = $_post;
			$sensor = $this->sensors->getSensor($id);
			if (!$sensor) {
				$out = ["status" => 404, "message" => "Senzor sa nenašiel"];
			} else if( $this->user->id != $sensor->device->user_id ) {
				Services\Logger::log( 'audit', Services\Logger::ERROR , 
					sprintf("Užívateľ #%s (%s) zkúsil editovať senzor patriaci zariadeniu užívateľa #%s", $this->user->id, $this->user->getIdentity()->email, $sensor->device->user_id));
				$this->user->logout(true);
				$out = ["status" => 500, "message" => "K tomuto senzoru nemáte oprávnený prístup!"];
			} else {
				unset($values['dev_name'], $values['dev_desc'], $values['user_id'], $values['unit']); 
				$out = ($this->sensors->save($id, $values) === null) ? ["status" => 500, "message" => "Chyba pri ukladaní údajov senzora."] : $this->sensors->getAndCheckSensorAccess($id);
			}
		}
		$this->sendJson($out);
	}

	public function actionSensordelete(int $id) : void {
		
		$sensor = $this->sensors->getAndCheckSensorAccess($id);
		if ($sensor['status'] != 200) {
			$out = $sensor;
		} else {
			try {

				$this->sensors->deleteSensor($id);
				$out = ["status" => 200, "message" => "Senzor bol vymazaný."];
			} catch (\Exception $e) {
				$out = ["status" => 500, "message" => "Chyba pri mazaní senzora: " . $e->getMessage()];
			}
		}
		
		$this->sendJson($out);
	}
}
