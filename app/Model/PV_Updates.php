<?php

declare(strict_types=1);

namespace App\Model;

use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;

/**
 * Model, ktory sa stara o tabulku updates
 * 
 * Posledna zmena 14.11.2026
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2022 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.5
 */
class PV_Updates extends Table
{
	protected string $tableName = 'updates';

	public function getOtaUpdates(int $id, bool $return_as_array = false): Selection|array|null
	{
		$_t = $this->findBy(["device_id" => $id])->order("id ASC");
		$_t = $_t->count() ? $_t : null;
		if ($return_as_array && $_t) {
			$_o = [];
			foreach ($_t as $row) {
				$_o[] = [
					'id' => $row->id,
					'fromVersion' => $row->fromVersion,
					'fileHash' => $row->fileHash,
					'filename' => $row->filename,
					'inserted' => $this->formatDateTimeValue($row->inserted),
					'downloaded' => $this->formatDateTimeValue($row->downloaded),
				];
			}
			$_t = $_o;
		}
		return $_t;
	}

	/** Vráti aktívnu OTA aktualizáciu pre dané zariadenie (t.j. takú, ktorá ešte nebola stiahnutá) */
	public function getActiveOtaUpdate(int $id, bool $return_as_array = false): ActiveRow|array|null
	{
		$_t = $this->findOneBy(["device_id" => $id, "downloaded" => null]);
		if ($return_as_array && $_t) {
			$_t = [
				'id' => $_t->id,
				'fromVersion' => $_t->fromVersion,
				'fileHash' => $_t->fileHash,
				'filename' => $_t->filename,
				'inserted' => $this->formatDateTimeValue($_t->inserted),
			];
		}
		return $_t;
	}

	public function getUpdateById(int $id): ActiveRow|null
	{	
		return $this->find(["id" => $id]);
	}

	/**
	 * Zmaže Update
	 * @param int $deviceId
	 * @param int $updateId
	 * @param string $datadir
	 * @return int Počet zmazaných položiek
	 */
	public function otaDeleteUpdate(int $deviceId, int $updateId, string $datadir): string
	{
		$_t = $this->findOneBy(["id" => $updateId, "device_id" => $deviceId]);
		
		if ($_t == null) return "Aktualizácia s id: ".$updateId." pre zariadenie ".$deviceId." sa nenašla.";

		// Chýbajúci súbor nebráni zmazaniu záznamu (inak by v DB ostal záznam, ktorý sa nedá zmazať)
		$file = $datadir . DIRECTORY_SEPARATOR . basename((string) $_t->filename);
		if ($_t->filename && is_file($file) && !unlink($file)) {
			return "Súbor: " . $file . " sa nepodarilo zmazať";
		}
		return $_t->delete() == 1 ? "OK" : "Chyba v DB!";
	}

	/**
	 * @return int záznamu alebo -1, pokiaľ pre dané zariadenie a verziu už existuje
	 */
	public function otaUpdateCreate(int $id, string $fromVersion, string $fileHash, string $filename, bool $return_as_array = false): ActiveRow|array|int|null
	{
		$rs1 = $this->findBy(["device_id" => $id, "fromVersion" => $fromVersion])->count();
		if ($rs1 != 0) {
			return -1;
		} else {
			$_t = $this->add([
				'device_id' => $id,
				'fromVersion' => $fromVersion,
				'fileHash' => $fileHash,
				'filename' => $filename,
				'inserted' => new \DateTime(),
			]);
			if ($return_as_array && $_t) {
				$_t = [
					'id' => $_t->id,
					'fromVersion' => $_t->fromVersion,
					'fileHash' => $_t->fileHash,
					'filename' => $_t->filename,
					'inserted' => $this->formatDateTimeValue($_t->inserted),
					'downloaded' => $this->formatDateTimeValue($_t->downloaded),
				];
			}
			return $_t;
		}
	}

	public function setUpdateTime(int $updateId): void
	{
		$this->save($updateId, [
			'downloaded' => new \DateTime(),
		]);
	}
}
