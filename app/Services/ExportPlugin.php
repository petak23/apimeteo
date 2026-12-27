<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Rozhranie pre export nameraných hodnôt (volá ho CrontaskPresenter::renderExport).
 *
 * 04.12.2026 (todo_2026-11-28.md, bod 9): Nahrádza vyťahovanie služby 'exportPlugin'
 * priamo z DI kontajnera. Implementáciu zaregistruj v config/services.neon,
 * napr. `- App\Services\MojExport`. CrontaskPresenter ju dostane cez autowiring.
 * Ak služba nie je zaregistrovaná, export sa preskočí.
 *
 * Parametre ani návratová hodnota nemajú natívne typy, aby s rozhraním boli
 * kompatibilné aj existujúce implementácie bez typov.
 */
interface ExportPlugin
{
	/**
	 * Exportuje jeden záznam z tabuľky measures.
	 * Hodnoty senzora a zariadenia môžu byť null (LEFT JOIN v CrontaskDataSource::getExportData()).
	 *
	 * @param int $id                         measures.id
	 * @param \DateTimeInterface $dataTime    čas merania
	 * @param \DateTimeInterface $serverTime  čas prijatia serverom
	 * @param float|null $value               nameraná hodnota (out_value)
	 * @param int $sensorId
	 * @param string|null $sensorName
	 * @param int|null $deviceId
	 * @param string|null $deviceName
	 * @param int|null $userId
	 * @return int 0 = úspech, iná hodnota = kód chyby (export sa zastaví)
	 */
	public function exportRecord(
		$id,
		$dataTime,
		$serverTime,
		$value,
		$sensorId,
		$sensorName,
		$deviceId,
		$deviceName,
		$userId
	);
}
