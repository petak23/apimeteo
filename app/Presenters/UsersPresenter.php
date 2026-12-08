<?php

declare(strict_types=1);

namespace App\Presenters;

use Nette;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Nette\Utils\Validators;
//use Nette\Utils\Random;

/**
 * Prezenter pre pristup k api užívateľov.
 * Posledna zmena(last change): 08.12.2026
 *
 * Modul: API
 *
 * @author Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2025 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.0.5
 * @help 1.) https://forum.nette.org/cs/28370-data-z-post-request-body-reactjs-appka-se-po-ceste-do-php-ztrati
 * @help 2.) https://www.php.net/manual/en/function.checkdnsrr.php#48157
 */
class UsersPresenter extends BasePresenter
{
	/**
	 * Vráti zoznam všetkých užívateľov – len pre administrátora.
	 * ACL povoľuje roli active zdroj Users:default, preto sa rola overuje aj tu. */
	public function actionDefault(): void
	{
		if ((int) $this->identityData('id_user_roles') <= 3) {
			$this->sendJson([
				'status' => 403,
				'reason' => 'no_permission',
				'message' => 'Nemáte oprávnenie na vykonanie tejto akcie.',
			]);
		}
		$this->sendJson($this->user_main->getUsers(true));
	}

	private function _sendUserJson(
		int $status = 400,
		string $message = 'Error user action',
		mixed $user_data = null,
		string|null $token = null,
		mixed $permission = null
	): void
	{
		$this->sendJson([
				'status' => $status, 
				'message' => $message,
				'user' => $user_data,
				'token' => $token,
				'permission' => $permission,
			]);
	}

	/**
	 * Vráti(cez sendJson) konkrétneho užívateľa. 
	 * Ak je id = 0 vráti aktuálne prihláseného užívateľa, inak 
	 * vráti užívateľa so zadaným id, ale len ak prihlásený užívateľ je admin
	 * Ak užívateľ nie je prihlásený, tak vráti info
	 */
	public function actionUser(int $id = 0): void
	{
		$usr = $this->user;
		if (!$usr->isLoggedIn()) {
			$this->_sendUserJson(401, 'Užívateľ nie je prihlásený!');
		}
		$_tmp = $this->user_main->getUser(
				($id != 0 && (int) $this->identityData('id_user_roles') > 3) ? $id : $usr->getId(),
				$usr->getId(),
				$this->template->baseUrl,
				true
		);
		unset($_tmp['data']['new_password_key'], 
					$_tmp['data']['new_password_requested'], 
					$_tmp['data']['comm_id'],
					$_tmp['data']['self_enroll'],
					$_tmp['data']['self_enroll_code'],
					$_tmp['data']['self_enroll_error_count'],
					$_tmp['data']['role'], // TODO @deprecadet
				);
		$permission = $this->user_permission->getAllowedPermission((int) $this->identityData('id_user_roles'), true);
		$this->_sendUserJson($_tmp['status'], "", $_tmp['data'],
											$this->identityData('comm_id'), 
											$permission);
	}

	public function actionLogIn(): void
	{
		$_post = json_decode(file_get_contents("php://input"), true); // @help 1.)
		$_post = is_array($_post) ? $_post + ['email' => '', 'password' => ''] : ['email' => '', 'password' => ''];
		
		try {
			if (!is_string($_post['email']) || !Validators::isEmail($_post['email'])) { // Kontrola, či bol zadaný email v správnom tvare
				throw new Nette\InvalidArgumentException("Zadajte email v správnom tvarey.");
			}
			if (!Validators::is($_post['password'], "string:6..")) { // Kontrola dĺžky hesla
				throw new Nette\InvalidArgumentException("Heslo musí mať minimálne 6 znakov.");
			}
			
			$this->user->login($_post['email'], $_post['password']);
			
			$this->actionUser();

		} catch (\App\Exceptions\UserNotEnrolledException $e) {
			$this->_sendUserJson(403, 'Registrácia ešte nebola dokončená. Zadajte, prosím, kód z e-mailu.');
		} catch (Nette\Security\AuthenticationException $e) {
			$this->_sendUserJson(500, 'Uživateľské meno alebo heslo je nesprávne!!!');
		} catch (Nette\InvalidArgumentException $e) {
			$this->_sendUserJson(500, $e->getMessage());
		}
		
	}

	public function actionLogOut() : void 
	{
		$this->user->logout(true);
		$this->_sendUserJson(200, "Užívateľ bol odhlásený.");	
	}

	/** Polia, ktoré si môže meniť každý užívateľ vo vlastnom profile */
	private const SAVE_FIELDS_USER = ['email', 'monitoring_token', 'id_lang'];

	/** Polia, ktoré môže navyše meniť len administrátor */
	private const SAVE_FIELDS_ADMIN = [
		'username', 'prefix', 'id_user_roles', 'id_user_state',
		'measures_retention', 'sumdata_retention', 'blob_retention',
	];

	/**
	 * 04.12.2026 (todo_2026-11-28.md, bod 10): Schéma pre actionSave.
	 * email je povinný a musí byť platný; ostatné povolené polia sú nepovinné skalárne hodnoty alebo null.
	 * Nepovolené kľúče schéma prepustí (otherItems) a odfiltruje ich až array_intersect_key, rovnako ako predtým.
	 * skipDefaults: chýbajúce polia sa nedoplnia ako null, takže sa v DB neprepíšu.
	 * @param string[] $allowed
	 */
	private function saveSchema(array $allowed): Schema
	{
		$fields = ['email' => Expect::string()->assert([Validators::class, 'isEmail'], 'email')->required()];
		foreach (array_diff($allowed, ['email']) as $field) {
			$fields[$field] = Expect::scalar()->nullable();
		}
		return Expect::structure($fields)->otherItems()->skipDefaults()->castTo('array');
	}

	/**
	 * Uloží údaje užívateľa.
	 * Bežný užívateľ môže meniť len svoj profil a len polia SAVE_FIELDS_USER,
	 * administrátor ľubovoľného užívateľa aj polia SAVE_FIELDS_ADMIN.
	 * Heslo, prihlasovacie a registračné údaje sa tu nemenia nikdy.
	 */
	public function actionSave(int $id): void
	{
		if (!$this->user->isLoggedIn()) {
			$this->_sendUserJson(401, 'Užívateľ nie je prihlásený!');
		}

		$isAdmin = (int) $this->identityData('id_user_roles') > 3;
		if (!$isAdmin && $this->user->getId() != $id) {
			$this->_sendUserJson(403, 'Nemáte dostatočné práva na zmenu údajov iného užívateľa!');
		}

		if ($this->user_main->getUser($id) === null) {
			$this->_sendUserJson(404, "Užívateľ s id: {$id} sa nenašiel!");
		}

		$allowed = $isAdmin ? [...self::SAVE_FIELDS_USER, ...self::SAVE_FIELDS_ADMIN] : self::SAVE_FIELDS_USER;

		// 04.12.2026 (todo_2026-11-28.md, bod 10): validácia cez Nette\Schema namiesto ručných kontrol.
		// Stavové kódy a správy sú rovnaké ako predtým (chybný email → 500, inak → 400).
		$errorPaths = [];
		$_post = $this->readJsonBody($this->saveSchema($allowed), $errorPaths);
		if ($_post === null) {
			if (in_array('email', $errorPaths, true)) {
				$this->_sendUserJson(500, 'Zadajte email v správnom tvare!!!');
			}
			$this->_sendUserJson(400, 'Nekorektné alebo chýbajúce data z formuláru');
		}

		$values = array_intersect_key($_post, array_flip($allowed));

		$this->user_main->save($id, $values);
		$this->actionUser($id);
	}

	/** 
	 * Zmení heslo užívateľa
	 * Admin môže meniť heslo ktorémukoľvek užívateľovi, bežný užívateľ len svoje vlastné ale musí byť prihlásený a zadať aj staré heslo
	 * @param int $id Id užívateľa, ktorého heslo sa má zmeniť
	 */
	public function actionPasswordChange(int $id): void
	{
		// Kontrola prihlásenia
		if ($this->user->isLoggedIn() === false) {
			$this->_sendUserJson(401, 'Užívateľ nie je prihlásený!');
			return;
		}
		// Kontrola práv na zmenu hesla iného užívateľa
		if ((int) $this->identityData('id_user_roles') < 4 && $this->user->getId() != $id) {
			$this->_sendUserJson(403, 'Nemáte dostatočné práva na zmenu hesla iného užívateľa!');
			return;
		}
		
		// 04.12.2026 (todo_2026-11-28.md, bod 10): validácia cez Nette\Schema (obe heslá povinné reťazce, iné kľúče sa ignorujú)
		// Nové heslo má min. 6 znakov, rovnako ako vyžaduje actionLogIn
		$_post = $this->readJsonBody(Expect::structure([
			'old_password' => Expect::string()->required(),
			'new_password' => Expect::string()->min(6)->required(),
		])->otherItems()->castTo('array'));
		if ($_post === null) {
			$this->_sendUserJson(400, 'Nekorektné alebo chýbajúce data z formuláru');
		}
		
		try {
			$this->user_main->changePassword($id, $_post['old_password'], $_post['new_password']);
			$this->_sendUserJson(200, 'Heslo bolo zmenené.');
		} catch (Nette\InvalidArgumentException $e) {
			$this->_sendUserJson(500, $e->getMessage());
		}
	}
}