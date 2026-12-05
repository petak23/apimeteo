<?php

declare(strict_types=1);

namespace App\Model;

use App\Exceptions\NoSessionException;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\DateTime;

/**
 * Model, ktorý sa stará o tabuľku sessions
 * 
 * Posledná zmena 17.07.2026
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2021 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.5
 */
class PV_Sessions extends Table
{

  protected string $tableName = 'sessions';

	public function createLoginSession(int $deviceId, String $hash, String $key, String $remoteIp): int
	{
		$this->deleteSession($deviceId);
		$row = $this->add([
			'hash' => $hash,
			'device_id' => $deviceId,
			'started' => new DateTime,
			'session_key' => $key,
			'remote_ip' => $remoteIp
		]);

		// 04.12.2026 (todo_2026-11-28.md, bod 7): návratový typ int – pri strict_types sa id už nepretypuje automaticky
		return (int) $row->id;
	}

  public function deleteSession(int $id): void
  {
		$tmp = $this->findBy(["device_id" => $id]);
		if ($tmp->count() > 0) $tmp->delete();
  }

  public function getSessionById(int $sessionId) : ActiveRow|null 
  {
    return $this->find($sessionId);
  }

	/**
	 * Check session validity. 
	 * Throws NoSessionException when session is not valid. 
	 */
	public function checkSessionPV(int $sessionId, string $sessionHash): ActiveRow|null
	{
		$session = $this->find($sessionId);
		if ($session == null) {
			throw new NoSessionException("Session {$sessionId} not found.");
		}

		if (!hash_equals((string) $session->hash, $sessionHash)) {
			throw new NoSessionException("Bad hash");
		}

		$now = new DateTime;
		// Životnosť session 1 deň
		if ($now->diff($session->started)->days > 0) {
			throw new NoSessionException("session expired", 401);
		}

		return $session;
	}

  /**
	 * Check session validity. 
	 * Throws NoSessionException when session is not valid. 
	 * @deprecated Use checkSessionPV() instead
	 */
	public function checkSession(int $sessionId, string $sessionHash): SessionDevice
	{
		$session = $this->find($sessionId);
		if ($session == null) {
			throw new NoSessionException("Session {$sessionId} not found.");
		}

		if (!hash_equals((string) $session->hash, $sessionHash)) {
			throw new NoSessionException("Bad hash");
		}

		$now = new DateTime;
		// Životnosť session 1 deň
		if ($now->diff($session->started)->days > 0) {
			throw new NoSessionException("session expired");
		}

		$rc = new SessionDevice();
		$rc->sessionId = $sessionId;
		$rc->sessionKey = $session->session_key;
		$rc->deviceId = $session->device_id;
    
		return $rc;
	}
}
