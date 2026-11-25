<?php
declare(strict_types=1);

use App\Services\ApiConfig;
use Nette\Utils\DateTime;
use Nette\Utils\Json;
use Tester\Assert;
use Tester\HttpAssert;
use Tester\TestCase;

$container = require __DIR__ . '/bootstrap.php';

class CommPresenterTest extends TestCase
{
	private const BaseUrl = 'http://localhost/apimeteo/comm';
	private const DeviceName = 'AA:testdevice';
	private const AppName = 'TestApp';

	private string $masterPassword;

	public function __construct(
		private Nette\DI\Container $container,
	) {}

	protected function setUp(): void
	{
		$this->masterPassword = (string) $this->container->getByType(ApiConfig::class)->getConfig('masterPassword');
	}


	/** Prihlási testovacie zariadenie a vráti dekódovanú odpoveď (session_id, session_hash, ...) */
	private function login(): ?array
	{
		$now = DateTime::from(null)->format('d.M.Y H:i:s');
		$data = [
			'login_time' => $now,
			'comm_key' => hash('sha256', self::DeviceName . $this->masterPassword . $now . self::AppName),
			'device_name' => self::DeviceName,
			'appname' => self::AppName,
			'rssi' => -88,
			'uptime' => '2',
		];

		$response = HttpAssert::fetch(
			self::BaseUrl . '/login',
			method: 'POST',
			headers: ['Accept: application/json'],
			body: json_encode($data),
		);
		$response
			->expectCode(200)
			->expectHeader('Content-Type', contains: 'json')
			->expectBody(contains: '"status":200')
			->expectBody(function (string $body) use (&$result): bool {
				$result = Json::decode($body, forceArrays: true);
				return true;
			});

		return $result;
	}


	public function testDefaultAction()
	{
		$response = HttpAssert::fetch(self::BaseUrl);
		$response
			->expectCode(200)
			->expectHeader('Content-Type', contains: 'json')
			->expectBody(contains: '"status":200');
	}


	public function testLoginAction()
	{
		$login = $this->login();
		Assert::type('int', $login['session_id']);
		Assert::type('string', $login['session_hash']);
	}


	/** Formát dát pozri CommPresenter::actionDatajson */
	public function testDatajsonAction()
	{
		$login = $this->login(); // čerstvá session pre testovacie zariadenie

		$sensors = [
			[
				'id' => 'te_test',
				'raw_value' => '6.58',
				'id_sensor_classes' => 1,
				'id_value_types' => 1,
				'preprocess_factor' => null,
			],
		];
		$lastMeasure = DateTime::from(null)->format('d.m.Y H:i:s');
		$priority = 1;

		// Rovnaký výpočet ako na serveri: data_length + ";" + json(sensors, last_measure, priority) + masterPassword
		$dataString = json_encode([
			'sensors' => $sensors,
			'last_measure' => $lastMeasure,
			'priority' => $priority,
		]);
		$dataLength = strlen($dataString);

		$data = [
			'sensors' => $sensors,
			'last_measure' => $lastMeasure,
			'priority' => $priority,
			'data_length' => $dataLength,
			'payload_hash' => hash('sha256', $dataLength . ';' . $dataString . $this->masterPassword),
			'log' => 'Test data send',
			'app_name' => self::AppName,
			'device_name' => self::DeviceName,
			'session_id' => $login['session_id'],
			'session_hash' => $login['session_hash'],
			'rssi' => -88,
			'uptime' => '50296',
		];

		$response = HttpAssert::fetch(
			self::BaseUrl . '/datajson',
			method: 'POST',
			headers: ['Accept: application/json'],
			body: json_encode($data),
		);
		$response
			->expectCode(200)
			->expectHeader('Content-Type', contains: 'json')
			->expectBody(contains: '"status":200');
	}


	/** Adresár, z ktorého CommPresenter::actionUpdate posiela súbory aktualizácií */
	private function getDataDir(): string
	{
		return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data';
	}


	/**
	 * Vytvorí testovaciu OTA aktualizáciu (súbor + záznam v DB), zavolá $test a nakoniec ju zmaže.
	 * @param \Closure(Nette\Database\Table\ActiveRow $update, string $content): void $test
	 */
	private function withTestUpdate(int $deviceId, \Closure $test): void
	{
		$updates = $this->container->getByType(App\Model\PV_Updates::class);
		$uid = uniqid();
		$filename = "test_update_{$uid}.bin";
		$content = random_bytes(1024);
		$file = $this->getDataDir() . DIRECTORY_SEPARATOR . $filename;
		file_put_contents($file, $content);

		$update = $updates->otaUpdateCreate($deviceId, "test-{$uid}", hash('sha256', $content), $filename);
		try {
			Assert::type(Nette\Database\Table\ActiveRow::class, $update);
			$test($update, $content);
		} finally {
			$updates->otaDeleteUpdate($deviceId, $update->id, $this->getDataDir()); // zmaže aj súbor
			if (is_file($file)) unlink($file);
		}
	}


	/** Formát pozri CommPresenter::actionUpdate – hlavička x-ra-1: "<session_id>:<session_hash>" */
	public function testUpdateAction()
	{
		$login = $this->login();

		$this->withTestUpdate($login['device_id'], function ($update, string $content) use ($login): void {
			HttpAssert::fetch(
				self::BaseUrl . '/update/' . $update->id,
				headers: ["x-ra-1: {$login['session_id']}:{$login['session_hash']}"],
			)
				->expectCode(200)
				->expectHeader('Content-Type', contains: 'application/octet-stream')
				->expectHeader('x-ra-1', hash('sha256', $content)) // SHA256 súboru ako hex
				->expectBody($content);

			// Po stiahnutí musí byť nastavený čas stiahnutia
			$fresh = $this->container->getByType(App\Model\PV_Updates::class)->getUpdateById($update->id);
			Assert::notNull($fresh->downloaded);
		});
	}


	public function testUpdateActionWithoutHeader()
	{
		$login = $this->login();

		$this->withTestUpdate($login['device_id'], function ($update): void {
			HttpAssert::fetch(self::BaseUrl . '/update/' . $update->id)
				->expectCode(403)
				->expectBody(contains: 'Auth err 1.');
		});
	}


	public function testUpdateActionBadSessionHash()
	{
		$login = $this->login();

		$this->withTestUpdate($login['device_id'], function ($update) use ($login): void {
			HttpAssert::fetch(
				self::BaseUrl . '/update/' . $update->id,
				headers: ["x-ra-1: {$login['session_id']}:zlyHash"],
			)
				->expectCode(403)
				->expectBody(contains: 'Bad hash');
		});
	}


	public function testUpdateActionNonexistentUpdate()
	{
		$login = $this->login();

		HttpAssert::fetch(
			self::BaseUrl . '/update/999999999',
			headers: ["x-ra-1: {$login['session_id']}:{$login['session_hash']}"],
		)
			->expectCode(403)
			->expectBody(contains: 'Auth err 2.');
	}
}

(new CommPresenterTest($container))->run();
