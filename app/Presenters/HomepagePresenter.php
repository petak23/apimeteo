<?php

declare(strict_types=1);

namespace App\Presenters;

/**
 * Domáci presenter pre API.
 * Posledna zmena(last change): 07.12.2026
 *
 * Modul: API
 *
 * @author Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.0.4
 */
class HomepagePresenter extends BasePresenter
{
	public function renderDefault(): void
	{
		$_u = $this->user->isLoggedIn() ? $this->user_main->getUser($this->user->getId()) : null;

		$this->template->monitoring_token = $_u !== null ? $_u->monitoring_token : null;
		$this->template->user_id = $_u !== null ? (int)$_u->id : null;
	}

	public function actionMyAppSettings(): void
	{
		// masterPassword sa nevracia nikomu, ani prihláseným (dali by sa ním podpisovať správy zariadení)
		$out = $this->config->getPublicConfig();
		$out['basePath'] = $this->template->basePath;
		$this->sendJson($out);
	}
}
