<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model;
use Nette;

/**
 * Presenter pre prácu s monitoringom
 * Posledna zmena 06.12.2026
 * 
 * @author     Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2022 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version    1.0.2
 */
final class MonitorPresenter extends BasePresenter
{
  use Nette\SmartObject;

  // Database tables
  /** @var Model\PV_Devices @inject */
  public $devices;

  // http://apimeteo.echo-msz.eu/monitor/show/aaabbb/2/
  public function renderShow(string $token, string $id)
  {
    $userData = $this->user_main->getUser((int)$id);
    if ($userData == null) {
      $this->error('Užívateľ s daným id nebol nájdený...');
    }
    // 28.11.2026 (todo_2026-11-28.md, bod 4): porovnanie tokenu cez hash_equals() (ochrana proti timing útoku)
    if (!$token || !is_string($userData['monitoring_token'] ?? null) || !hash_equals($userData['monitoring_token'], $token)) {
      $this->error('Token nesúhlasí.');
    }
    $this->template->devices = $this->devices->getDevicesUser((int)$id);

    $response = $this->getHttpResponse();
    $response->setHeader('Cache-Control', 'no-cache');
    $response->setExpiration('1 sec');
  }
}
