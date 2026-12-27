<?php
declare(strict_types=1);

/**
 * 04.12.2026 (todo_2026-11-28.md, bod 13): Integračné testy kontroly vlastníctva a tokenov cez HTTP na localhost.
 *
 * Pokrýva:
 *  - errors_todo.md bod 3  – Devices:device cudzieho zariadenia (passphrase smie vidieť len vlastník)
 *  - errors_todo.md bod 4  – Sensors:sensors / measures / measureslast cudzích senzorov
 *  - errors_todo.md bod 5  – Users:save cudzieho účtu a zmena vlastnej roly
 *  - errors_todo.md bod 29 – View:edit cudzieho grafu a presun grafu inému užívateľovi
 *  - todo_2026-11-28.md bod 4  – zlý a NULL token pre json/data a monitor/show
 *  - todo_2026-11-28.md bod 10 – Sensors:sensoredit (cudzí senzor, zmena device_id)
 *
 * Každý test si v setUp() vytvorí vlastné dočasné dáta (2 užívatelia so známym heslom, ich zariadenia,
 * senzor a graf užívateľa A) a v tearDown() ich zmaže. Existujúce dáta v DB sa nemenia.
 * Užívateľ A = vlastník, užívateľ B = iný prihlásený užívateľ.
 */

use Nette\Database\Explorer;
use Nette\Security\Passwords;
use Nette\Utils\Json;
use Nette\Utils\Random;
use Tester\Assert;
use Tester\TestCase;

$container = require __DIR__ . '/bootstrap.php';


/** Jednoduchý HTTP klient s vlastnými cookies (session) – jeden klient = jeden prihlásený užívateľ / hosť */
final class OwnershipHttpClient
{
	private \CurlHandle $curl;

	public function __construct(private string $baseUrl)
	{
		$this->curl = curl_init();
		curl_setopt($this->curl, CURLOPT_COOKIEFILE, ''); // cookies len v pamäti tohto klienta
		curl_setopt($this->curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($this->curl, CURLOPT_HTTPHEADER, ['Accept: application/json', 'Content-Type: application/json']);
	}

	/** @return array{code: int, body: string, json: mixed} */
	public function request(string $method, string $path, ?array $body = null): array
	{
		curl_setopt($this->curl, CURLOPT_URL, $this->baseUrl . $path);
		curl_setopt($this->curl, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($this->curl, CURLOPT_POSTFIELDS, $body === null ? '' : Json::encode($body));
		$raw = curl_exec($this->curl);
		$code = (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
		$raw = is_string($raw) ? $raw : '';
		try {
			$json = Json::decode($raw, forceArrays: true);
			$summary = $raw;
		} catch (\Nette\Utils\JsonException) {
			$json = null;
			// HTML (napr. chybová stránka Tracy) – do správy testu stačí <title>
			$summary = preg_match('~<title>(.*?)</title>~s', $raw, $m) ? "HTML: {$m[1]}" : substr($raw, 0, 300);
		}
		return ['code' => $code, 'body' => "HTTP {$code} {$summary}", 'json' => $json];
	}

	public function get(string $path): array
	{
		return $this->request('GET', $path);
	}

	public function post(string $path, array $body): array
	{
		return $this->request('POST', $path, $body);
	}
}


final class OwnershipTest extends TestCase
{
	private const BaseUrl = 'http://localhost/apimeteo';
	private const Password = 'TestHeslo-123';

	private Explorer $db;

	/** @var array{a: array<string, mixed>, b: array<string, mixed>} vytvorené fixtúry */
	private array $f;

	public function __construct(
		private Nette\DI\Container $container,
	) {
		$this->db = $container->getByType(Explorer::class);
	}


	protected function setUp(): void
	{
		$passwords = $this->container->getByType(Passwords::class);
		$config = $this->container->getByType(App\Services\Config::class);
		$suffix = Random::generate(6, 'a-z0-9');

		foreach (['a', 'b'] as $who) {
			$prefix = "t{$who}{$suffix}";
			$user = $this->db->table('user_main')->insert([
				'username' => "test-{$who}-{$suffix}",
				'email' => "ownership-{$who}-{$suffix}@example.test",
				'phash' => $passwords->hash(self::Password),
				'prefix' => $prefix,
				'id_user_roles' => 3, // active
				'id_user_state' => 10, // prihlásiteľný
				// užívateľ B nemá monitoring_token (test NULL tokenu)
				'monitoring_token' => $who === 'a' ? "mon-{$suffix}-" . Random::generate(20) : null,
			]);
			$devName = "dev{$who}";
			$device = $this->db->table('devices')->insert([
				'name' => "{$prefix}:{$devName}",
				'passphrase' => $config->encrypt("pass-{$who}-{$suffix}", $devName),
				'user_id' => $user->id,
				'desc' => "Testovacie zariadenie {$who}",
				// zariadenie B má monitoring a blob_token NULL – detail nesmie spadnúť (todo_2026-11-28.md, bod 15)
				'monitoring' => $who === 'a' ? 0 : null,
				'blob_token' => $who === 'a' ? "blob-{$suffix}-" . Random::generate(20) : null,
				// zariadenie B nemá json_token (test NULL tokenu)
				'json_token' => $who === 'a' ? "json-{$suffix}-" . Random::generate(20) : null,
			]);
			$sensor = $this->db->table('sensors')->insert([
				'device_id' => $device->id,
				'name' => "sens{$who}",
				'id_value_types' => 1,
				'msg_rate' => 3600,
				'desc' => 'pôvodný popis',
			]);
			$this->f[$who] = [
				'user' => (int) $user->id,
				'email' => (string) $user->email,
				'monitoring_token' => $user->monitoring_token,
				'device' => (int) $device->id,
				'json_token' => $device->json_token,
				'passphrase' => "pass-{$who}-{$suffix}",
				'sensor' => (int) $sensor->id,
			];
		}

		$view = $this->db->table('views')->insert([
			'name' => 'Testovací graf A',
			'vdesc' => 'popis',
			'token' => "view-{$suffix}-" . Random::generate(20),
			'vorder' => 1,
			'id_user_main' => $this->f['a']['user'],
		]);
		$this->f['a']['view'] = (int) $view->id;
	}


	protected function tearDown(): void
	{
		$users = array_column($this->f, 'user');
		$devices = array_column($this->f, 'device');
		$this->db->table('views')->where('id_user_main', $users)->delete();
		$this->db->table('sessions')->where('device_id', $devices)->delete();
		$this->db->table('sensors')->where('device_id', $devices)->delete();
		$this->db->table('devices')->where('id', $devices)->delete();
		$this->db->table('user_main')->where('id', $users)->delete();
	}


	/** Nový klient prihlásený ako užívateľ $who ('a' / 'b') */
	private function login(string $who): OwnershipHttpClient
	{
		$client = new OwnershipHttpClient(self::BaseUrl);
		$res = $client->post('/login', ['email' => $this->f[$who]['email'], 'password' => self::Password]);
		Assert::same(200, $res['json']['status'] ?? null, "Prihlásenie užívateľa {$who}: " . $res['body']);
		return $client;
	}

	private function guest(): OwnershipHttpClient
	{
		return new OwnershipHttpClient(self::BaseUrl);
	}

	/** Overí, že klient už nie je prihlásený (cudzí prístup má užívateľa odhlásiť) */
	private function assertLoggedOut(OwnershipHttpClient $client): void
	{
		Assert::same(401, $client->get('/user')['json']['status'] ?? null, 'Užívateľ mal byť odhlásený');
	}


	// --- errors_todo.md bod 3 – Devices:device ---

	public function testDeviceOwnerSeesPassphrase(): void
	{
		$res = $this->login('a')->get('/devices/device/' . $this->f['a']['device']);
		Assert::same(200, $res['json']['status'] ?? null, $res['body']);
		Assert::same($this->f['a']['passphrase'], $res['json']['data']['passphrase'] ?? null);
	}

	/** todo_2026-11-28.md bod 15 – zariadenie s monitoring = NULL a blob_token = NULL */
	public function testDeviceWithNullColumns(): void
	{
		$res = $this->login('b')->get('/devices/device/' . $this->f['b']['device']);
		Assert::same(200, $res['json']['status'] ?? null, $res['body']);
		Assert::true(array_key_exists('blobUrl', $res['json']['data'] ?? []), $res['body']); // kľúč zostáva v odpovedi
		Assert::null($res['json']['data']['blobUrl']);
		Assert::same($this->f['b']['passphrase'], $res['json']['data']['passphrase'] ?? null);
		Assert::count(1, $res['json']['data']['sensors'] ?? []);
	}

	public function testDeviceForeignIsRefused(): void
	{
		$b = $this->login('b');
		$res = $b->get('/devices/device/' . $this->f['a']['device']);
		Assert::same(500, $res['json']['status'] ?? null, $res['body']);
		Assert::notContains($this->f['a']['passphrase'], $res['body']);
		$this->assertLoggedOut($b);
	}

	public function testDeviceGuestIsRefused(): void
	{
		$res = $this->guest()->get('/devices/device/' . $this->f['a']['device']);
		Assert::same(401, $res['json']['status'] ?? null, $res['body']);
		Assert::notContains($this->f['a']['passphrase'], $res['body']);
	}


	// --- api.md – bezpečnosť: masterPassword, zoznam užívateľov, tajomstvá zariadení ---

	public function testAppSettingsHideMasterPassword(): void
	{
		$res = $this->login('a')->get('/homepage/myappsettings');
		Assert::true(isset($res['json']['appName']), 'Chýba appName');
		Assert::false(array_key_exists('masterPassword', $res['json']), 'masterPassword v odpovedi');
	}

	public function testUsersListIsOnlyForAdmin(): void
	{
		$res = $this->login('b')->get('/users');
		Assert::same(403, $res['json']['status'] ?? null);
		Assert::notContains($this->f['a']['email'], $res['body']);

		$this->db->table('user_main')->where('id', $this->f['b']['user'])->update(['id_user_roles' => 4]);
		$res = $this->login('b')->get('/users');
		Assert::same($this->f['a']['email'], $res['json'][$this->f['a']['user']]['email'] ?? null);
	}

	public function testDeviceListsHideSecrets(): void
	{
		$a = $this->login('a');
		$id = $this->f['a']['device'];
		$list = $a->get('/devices')['json']['data'][$id] ?? [];
		$sensors = $a->get('/sensors/' . $id)['json']['data'] ?? [];
		$created = $a->post('/devices/edit/0', ['name' => 'devnew', 'passphrase' => 'heslo123', 'json_token' => 'tajny-token']);
		$newId = $created['json']['device']['id'] ?? null;
		if ($newId !== null) {
			$this->db->table('devices')->where('id', $newId)->delete();
		}

		foreach (['devices' => $list, 'sensors' => $sensors, 'create' => $created['json']['device'] ?? []] as $case => $device) {
			Assert::true(isset($device['id'], $device['name']), $case);
			foreach (['passphrase', 'json_token', 'blob_token'] as $key) {
				Assert::false(array_key_exists($key, $device), "{$case}: {$key}");
			}
		}

		// detail pre vlastníka tokeny vracia (schválená výnimka)
		$detail = $a->get('/devices/device/' . $id)['json']['data'] ?? [];
		Assert::same($this->f['a']['json_token'], $detail['json_token'] ?? null);
	}


	// --- errors_todo.md bod 4 – senzory a merania ---

	public function testSensorsOfForeignDevice(): void
	{
		Assert::same(200, $this->login('a')->get('/sensors/' . $this->f['a']['device'])['json']['status'] ?? null);

		$b = $this->login('b');
		$res = $b->get('/sensors/' . $this->f['a']['device']);
		Assert::same(500, $res['json']['status'] ?? null, $res['body']);
		$this->assertLoggedOut($b);
	}

	public function testMeasuresOfForeignSensor(): void
	{
		// vlastník dostane priamo pole meraní (bez kľúča status)
		$res = $this->login('a')->get('/sensors/measures/' . $this->f['a']['sensor']);
		Assert::same(200, $res['code'], $res['body']);
		Assert::type('array', $res['json'], $res['body']);
		Assert::false(isset($res['json']['status']), $res['body']);

		$b = $this->login('b');
		$res = $b->get('/sensors/measures/' . $this->f['a']['sensor']);
		Assert::same(500, $res['json']['status'] ?? null, $res['body']);
		$this->assertLoggedOut($b);
	}

	public function testMeasuresLastOfNonPublicSensor(): void
	{
		// bez prihlásenia je measureslast povolené len pre verejné zariadenie (id 1)
		$res = $this->guest()->get('/sensor/last/' . $this->f['a']['sensor']);
		Assert::same(401, $res['json']['status'] ?? null, $res['body']);

		$res = $this->login('b')->get('/sensor/last/' . $this->f['a']['sensor']);
		Assert::same(500, $res['json']['status'] ?? null, $res['body']);
	}


	// --- errors_todo.md bod 5 – Users:save ---

	public function testSaveForeignUserIsRefused(): void
	{
		$res = $this->login('b')->post('/user/save/' . $this->f['a']['user'], ['email' => 'utok-' . $this->f['a']['email']]);
		Assert::same(403, $res['json']['status'] ?? null, $res['body']);
		Assert::same($this->f['a']['email'], $this->db->table('user_main')->get($this->f['a']['user'])->email);
	}

	public function testSaveOwnRoleIsIgnored(): void
	{
		$res = $this->login('b')->post('/user/save/' . $this->f['b']['user'], [
			'email' => $this->f['b']['email'],
			'id_user_roles' => 4, // admin – bežný užívateľ si rolu meniť nesmie
			'phash' => 'x',
		]);
		Assert::same(200, $res['json']['status'] ?? null, $res['body']);
		$row = $this->db->table('user_main')->get($this->f['b']['user']);
		Assert::same(3, (int) $row->id_user_roles);
		Assert::notSame('x', $row->phash);
	}


	// --- errors_todo.md bod 29 – View:edit ---

	public function testEditForeignViewIsRefused(): void
	{
		$res = $this->login('b')->post('/views/edit/' . $this->f['a']['view'] . '/', ['name' => 'cudzí']);
		Assert::same(403, $res['json']['status'] ?? null, $res['body']);
		Assert::same('Testovací graf A', $this->db->table('views')->get($this->f['a']['view'])->name);
	}

	public function testEditOwnViewCannotChangeOwner(): void
	{
		$res = $this->login('a')->post('/views/edit/' . $this->f['a']['view'] . '/', [
			'name' => 'Premenovaný graf',
			'id_user_main' => $this->f['b']['user'],
		]);
		Assert::same(200, $res['json']['status'] ?? null, $res['body']);
		$row = $this->db->table('views')->get($this->f['a']['view']);
		Assert::same('Premenovaný graf', $row->name);
		Assert::same($this->f['a']['user'], (int) $row->id_user_main);
	}


	// --- todo_2026-11-28.md bod 10 – Sensors:sensoredit ---

	public function testSensorEditOwnCannotChangeDevice(): void
	{
		$res = $this->login('a')->post('/sensor/edit/' . $this->f['a']['sensor'], [
			'desc' => 'nový popis',
			'device_id' => $this->f['b']['device'],
			'last_out_value' => 999,
		]);
		Assert::same(200, $res['json']['status'] ?? null, $res['body']);
		$row = $this->db->table('sensors')->get($this->f['a']['sensor']);
		Assert::same('nový popis', $row->desc);
		Assert::same($this->f['a']['device'], (int) $row->device_id);
		Assert::null($row->last_out_value);
	}

	public function testSensorEditForeignIsRefused(): void
	{
		$b = $this->login('b');
		$res = $b->post('/sensor/edit/' . $this->f['a']['sensor'], ['desc' => 'útok b']);
		Assert::same(500, $res['json']['status'] ?? null, $res['body']);
		$this->assertLoggedOut($b);

		// ACL povoľuje sensoredit aj hosťovi – musí dostať 401 (JSON), nie chybu
		$res = $this->guest()->post('/sensor/edit/' . $this->f['a']['sensor'], ['desc' => 'útok hosť']);
		Assert::same(401, $res['json']['status'] ?? null, $res['body']);

		Assert::same('pôvodný popis', $this->db->table('sensors')->get($this->f['a']['sensor'])->desc);
	}


	// --- todo_2026-11-28.md bod 4 – tokeny ---

	public function testJsonDataToken(): void
	{
		$guest = $this->guest();
		Assert::same('200', $guest->get("/json/data/{$this->f['a']['device']}/{$this->f['a']['json_token']}")['json']['status'] ?? null);

		$res = $guest->get("/json/data/{$this->f['a']['device']}/zly-token");
		Assert::same(403, $res['json']['status'] ?? null, $res['body']);

		// zariadenie bez tokenu (NULL v DB) nesmie prijať žiadny token
		$res = $guest->get("/json/data/{$this->f['b']['device']}/akykolvek-token");
		Assert::same(403, $res['json']['status'] ?? null, $res['body']);
	}

	public function testMonitorToken(): void
	{
		$guest = $this->guest();
		$res = $guest->get("/monitor/show/{$this->f['a']['monitoring_token']}/{$this->f['a']['user']}/");
		Assert::same(200, $res['code'], $res['body']);

		// zlý token → BadRequestException 404 ('Token nesúhlasí.'). Na localhoste ju Tracy (debug režim)
		// zobrazí ako stránku s kódom 500, na produkcii ju ErrorPresenter vráti ako 404 – overujeme príčinu, nie kód.
		foreach ([
			'zlý token' => "/monitor/show/zly-token/{$this->f['a']['user']}/",
			'NULL token v DB' => "/monitor/show/akykolvek-token/{$this->f['b']['user']}/",
		] as $case => $url) {
			$res = $guest->get($url);
			Assert::notSame(200, $res['code'], "{$case}: {$res['body']}");
			Assert::contains('Token nesúhlasí', $res['body'], $case);
		}
	}
}

(new OwnershipTest($container))->run();
