<?php

declare(strict_types=1);

namespace App\Model;

use Nette\Database;
use Nette\Utils\DateTime;

/**
 * Model starajuci sa o tabulku shmu (aktualne data zo stanice SHMU)
 *
 * Zdroj dat: SHMU, open data (https://opendata.shmu.sk), licencia CC BY 4.0
 *
 * Posledna zmena 21.12.2026
 *
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.1
 */
class Shmu extends Table
{
	protected string $tableName = 'shmu';

	/** Climatologicky indikativ (ind_kli) stanice Gánovce */
	public const STATION_ID = 11952;
	public const STATION_NAME = 'Gánovce';
	public const STATION_ELEVATION = 700; //m.n.m.

	/** Pocet dni, po ktorych sa zaznamy mazu (rok) */
	public const RETENTION_DAYS = 365;

	/** Mapovanie stlpcov DB -> kluce v JSON zo SHMU */
	private const COLUMNS = ['t', 'tprz', 'vlh_rel', 'tlak', 'vie_pr_rych', 'vie_max_rych', 'vie_pr_smer', 'zra_uhrn', 'zglo', 'sneh_pokr'];

	public function __construct(Database\Explorer $db)
	{
		parent::__construct($db);
	}

	/**
	 * Ulozi zaznam zo SHMU. Zdroj dodava cas v UTC, do DB sa uklada lokalny cas aplikacie (Europe/Prague).
	 * Ak zaznam pre danu stanicu a cas uz existuje, nic sa neuklada.
	 * @param array<string, mixed> $record zaznam z JSON feedu SHMU
	 * @return bool true ak bol zaznam pridany
	 */
	public function saveRecord(int $stationId, array $record): bool
	{
		$minuta = $record['minuta'] ?? null;
		if (!is_string($minuta)) {
			throw new \UnexpectedValueException("Záznam SHMÚ neobsahuje čas merania 'minuta'.");
		}
		$dataTime = (new DateTime($minuta, new \DateTimeZone('UTC')))
			->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		if ($this->findOneBy(['station_id' => $stationId, 'data_time' => $dataTime]) !== null) {
			return false;
		}

		$data = [
			'station_id' => $stationId,
			'data_time' => $dataTime,
			'server_time' => new DateTime(),
		];
		foreach (self::COLUMNS as $col) {
			$data[$col] = isset($record[$col]) && is_numeric($record[$col]) ? (float) $record[$col] : null;
		}
		$this->add($data);
		return true;
	}

	/**
	 * Vrati zaznamy stanice za poslednych $hours hodin (od najstarsieho), cas vo formate d.m.Y H:i:s
	 * @return array<int, array<string, mixed>>
	 */
	public function getLastHours(int $hours = 24): array
	{
		$from = (new DateTime())->modify("-{$hours} hour");
		$out = [];
		foreach ($this->findBy(['station_id' => self::STATION_ID, 'data_time >=' => $from])->order('data_time ASC') as $row) {
			$rec = ['data_time' => $this->formatDateTimeValue($row->data_time)];
			foreach (self::COLUMNS as $col) {
				$rec[$col] = $row->$col;
			}
			$out[] = $rec;
		}
		return $out;
	}

	/**
	 * Zmaze zaznamy starsie ako RETENTION_DAYS dni
	 * @return int pocet zmazanych zaznamov
	 */
	public function deleteOld(): int
	{
		$limit = new DateTime();
		$limit->modify('-' . self::RETENTION_DAYS . ' day');
		return $this->findBy(['data_time <' => $limit])->delete();
	}
}
