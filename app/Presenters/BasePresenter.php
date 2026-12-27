<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model;
use App\Services;
use Nette;
use Nette\Application\UI\Presenter;
use Nette\Http\IResponse;
use Nette\Schema;

use function in_array;


/**
 * Zakladny presenter pre vsetky presentery v module API
 * 
 * Posledna zmena(last change): 29.10.2026
 *
 * Modul: API
 *
 * @author Ing. Peter VOJTECH ml. <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.0.5
 */
abstract class BasePresenter extends Presenter
{

	// -- DB
	/** @var Model\User_main @inject */
	public $user_main;
	/** @var Model\User_permission @inject */
	public $user_permission;

	// -- Services
	/** @var Services\ApiConfig @inject */
	public $config;

	//#[Persistent]
	//public $language = 'sk';

	public string $api_version = "2026-12-10"; // Posledna zmena v API

	/** Pole s chybami pri uploade */
	public array $upload_error = [
		0 => "Bez chyby. Súbor úspešne nahraný.",
		1 => "Nahrávaný súbor je väčší ako systémom povolená hodnota!",
		2 => "Nahrávaný súbor je väčší ako je formulárom povolená hodnota!",
		3 => "Nahraný súbor bol nahraný len čiastočne...",
		4 => "Žiadny súbor nebol nahraný... Pravdepodobne ste vo formuláry žiaden nezvolili!",
		5 => "Upload error 5.",
		6 => "Chýbajúci dočasný priečinok!",
	];

	/** Vychodzie nastavenia */
	protected function startup(): void
	{
		parent::startup();

		$httpRequest = $this->getHttpRequest();
		$httpResponse = $this->getHttpResponse();

		// Rozlíšenie prostredia podľa hostname
		$isLocalhost = in_array($httpRequest->getUrl()->getHost(), ['localhost', '127.0.0.1'], true);

		$allowedOrigins = $isLocalhost
				? ['http://localhost:5173']
				: ['https://vuemeteo.echo-msz.eu'];

		$origin = $httpRequest->getHeader('Origin');
		if ($origin && in_array($origin, $allowedOrigins, true)) {
				$httpResponse->setHeader('Access-Control-Allow-Origin', $origin);
		} else {
				$httpResponse->setHeader('Access-Control-Allow-Origin', $allowedOrigins[0]);
		}
		$httpResponse->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
		$httpResponse->setHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization');
		$httpResponse->setHeader('Access-Control-Allow-Credentials', 'true');

		if ($httpRequest->getMethod() === 'OPTIONS') {
				$httpResponse->setCode(IResponse::S204_NoContent); // 204 = no content
				$this->terminate(); // okamžité ukončenie requestu
		}

		// Sprava uzivatela
		$user = $this->getUser(); //Nacitanie uzivatela

		// Kontrola ACL
		if (!($user->isAllowed($this->getName(), $this->getAction()))) {
			if (!$this->getUser()->isLoggedIn()) {
				$this->sendJson([
						'status' => 401,
						'reason' => 'not_logged_in',
						'message' => 'Táto akcia je povolená len pre prihlásených. Prihláste sa, prosím!'
				]);
			} else {
				$this->sendJson([
						'status' => 403,
						'reason' => 'no_permission',
						'message' => 'Nemáte oprávnenie na vykonanie tejto akcie.'
				]);
			}
		}
	}

	/**
	 * Vráti hodnotu z dát identity prihláseného užívateľa (email, prefix, id_user_roles, comm_id),
	 * alebo null, ak užívateľ nie je prihlásený alebo kľúč neexistuje. */
	protected function identityData(string $key): mixed
	{
		$identity = $this->getUser()->getIdentity();
		return $identity instanceof Nette\Security\SimpleIdentity ? ($identity->getData()[$key] ?? null) : null;
	}

	/**
	 * Overí, že prihlásený užívateľ je vlastníkom objektu ($ownerId = user_id).
	 * Ak nie je prihlásený, pošle 401. Ak je vlastník iný, zaloguje pokus do auditu,
	 * užívateľa odhlási a pošle 500 (rovnako ako PV_Sensors::getAndCheckSensorAccess).
	 * Pri chybe request ukončí (sendJson).
	 * @param string $what Popis objektu do logu, napr. "zariadeniu #5" */
	protected function requireOwner(int $ownerId, string $what): void
	{
		$user = $this->getUser();
		if (!$user->isLoggedIn()) {
			$this->sendJson(['status' => 401, 'message' => "Pre prístup k {$what} sa musíte prihlásiť!"]);
		}
		if ((int) $user->getId() !== $ownerId) {
			Services\Logger::log('audit', Services\Logger::ERROR,
				sprintf("Užívateľ #%s (%s) sa pokúšal o prístup k %s, ktoré patrí užívateľovi #%s",
					$user->getId(), $this->identityData('email'), $what, $ownerId));
			$user->logout(true);
			$this->sendJson(['status' => 500, 'message' => "K {$what} nemáte oprávnený prístup!"]);
		}
	}

	/**
	 * 04.12.2026 (todo_2026-11-28.md, bod 10): Načíta JSON telo požiadavky a overí ho schémou Nette\Schema.
	 * Vráti overené dáta ako pole, alebo null, ak telo nie je JSON objekt alebo nevyhovuje schéme.
	 * Do $errorPaths zapíše cesty polí, ktoré schéme nevyhoveli (napr. 'email'). Ak telo nie je JSON objekt,
	 * zostane pole prázdne. Volajúci podľa toho pošle rovnaký stavový kód a správu ako pred zavedením schém.
	 * @param string[] $errorPaths
	 * @return array<string, mixed>|null
	 */
	protected function readJsonBody(Schema\Schema $schema, ?array &$errorPaths = null): ?array
	{
		$errorPaths = [];
		$data = json_decode((string) file_get_contents('php://input'), true);
		if (!is_array($data)) {
			return null;
		}
		try {
			$out = (new Schema\Processor)->process($schema, $data);
		} catch (Schema\ValidationException $e) {
			foreach ($e->getMessageObjects() as $message) {
				$errorPaths[] = implode('.', $message->path);
			}
			return null;
		}
		return (array) $out;
	}

	public function beforeRender(): void
	{
		$this->template->api_version = $this->api_version;
	}
}
