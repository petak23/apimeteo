<?php

declare(strict_types=1);

namespace App\Model;

use Nette;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;
use Nette\Security\User;
use Nette\Utils\Strings;

use function strlen;

/**
 * Reprezentuje repozitar pre databázovu tabulku
 * 
 * Posledna zmena(last change): 04.12.2026
 * 
 * @author Ing. Peter VOJTECH ml <petak23@gmail.com>
 * @copyright  Copyright (c) 2012 - 2026 Ing. Peter VOJTECH ml.
 * @license
 * @link       http://petak23.echo-msz.eu
 * @version 1.0.7
 *
 */
abstract class Table
{

	use Nette\SmartObject;

	/** @var Nette\Database\Explorer */
	protected $connection;

	protected string $tableName = "";
	protected User $user;

	/**
	 * 28.11.2026 (todo_2026-11-28.md, bod 14): PHPDoc zosúladený s natívnym typom (Context je v Nette zastaraný)
	 * @param Nette\Database\Explorer $db
	 * @throws Nette\InvalidStateException */
	public function __construct(Nette\Database\Explorer $db)
	{
		$this->connection = $db;
		if (!strlen($this->tableName)) {
			$class = get_class($this);
			throw new Nette\InvalidStateException("Názov tabuľky musí byť definovaný v $class::\$tableName.");
		}
	}

	/** 
	 * Vracia celu tabulku z DB
	 * @return Selection */
	protected function getTable(): Selection
	{
		return $this->connection->table($this->tableName);
	}

	/** 
	 * V poli vrati info o jednotlivych stlpcoch tabulky
	 * @return array */
	public function getTableColsInfo(): array
	{
		$pom = $this->connection->getConnection()->getDriver()->getColumns($this->tableName);
		$out = [];
		foreach ($pom as $key => $value) {
			$out[$key] = $value["vendor"];
		}
		return $out;
	}

	/** 
	 * Funkcia v poli vrati zakladne info. o pripojeni.
	 * @return array */
	public function getDBInfo(): array
	{
		$pom = explode(":", $this->connection->getConnection()->getDsn());
		$out = [];
		foreach (explode(";", $pom[1]) as $v) {
			$t = explode("=", $v);
			$out[$t[0]] = $t[1];
		}
		return $out;
	}

	/** 
	 * Vracia vsetky zaznamy z DB
	 * @return Selection */
	public function findAll(): Selection
	{
		return $this->getTable();
	}

	/** 
	 * Vracia vyfiltrovane zaznamy na zaklade vstupneho poľa */
	public function findBy(string|array $by): Selection
	{
		return $this->getTable()->where($by);
	}

	/** 
	 * Rovnak ako findBy ale vracia len jeden zaznam */
	public function findOneBy(string|array $by): ?ActiveRow
	{
		return $this->findBy($by)->limit(1)->fetch();
	}

	/** 
	 * Vracia zaznam s danym primarnym klucom
	 * @param mixed $id primary key
	 * @return ActiveRow|null */
	public function find($id): ?ActiveRow
	{
		return $this->getTable()->get($id);
	}

	/** 
	 * Hlada jednu polozku podla specifickeho nazvu a min. urovne registracie uzivatela
	 * @param string $spec_nazov Specificky nazov
	 * @param int $id_reg Min. uroven registracie 
	 * @return ActiveRow|null */
	public function hladaj_spec(string $spec_nazov, int $id_reg = 5): ?ActiveRow
	{
		return $this->findOneBy(["spec_nazov" => $spec_nazov, "id_user_roles <= " . $id_reg]);
	}

	/** 
	 * Hlada jednu polozku podla id a min. urovne registracie uzivatela
	 * @param int $id Id polozky
	 * @param int $id_reg Min. uroven registracie
	 * @return ActiveRow|null */
	public function hladaj_id(int $id = 0, int $id_reg = 5)
	{
		return $this->findOneBy(["id" => $id, "id_user_roles <= " . $id_reg]);
	}

	/** 
	 * Zmeni spec nazov na '-' ak min. uroven registracie uzivatela suhlasi
	 * @param string $spec_nazov Specificky nazov
	 * @param int $id_reg Min. uroven registracie */
	public function delSpecNazov(string $spec_nazov, int $id_reg)
	{
		$this->hladaj_spec($spec_nazov, $id_reg)->update(['spec_nazov' => '-']);
	}

	/** 
	 * Funkcia skontroluje a priradi specificky nazov pre polozku
	 * @param string $nazov nazov clanku
	 * @return string */
	public function najdiSpecNazov(string $nazov): string
	{
		//Prevedie na tvar pre URL s tym, ze _ akceptuje
		$spec_nazov = Strings::webalize($nazov, '_');
		$pom = 0;
		if ($this->hladaj_spec($spec_nazov)) {
			do {
				$pom++;
			} while ($this->hladaj_spec($spec_nazov . $pom));
		}
		return $spec_nazov . ($pom == 0 ? '' : $pom);
	}

	/** 
	 * Prida zaznam(y) do tabulky
	 * @param  iterable $data array($column => $value)|\Traversable|Selection for INSERT ... SELECT
	 * @return ActiveRow|int|bool Returns IRow or number of affected rows for Selection or table without primary key */
	public function add(iterable $data)
	{
		return $this->getTable()->insert($data);
	}

	/** 
	 * Opravy v tabulke zaznam s danym id
	 * @param mixed $id primary key
	 * @param iterable $data (column => value)
	 * @return ActiveRow|null */
	public function oprav($id, iterable $data): ?ActiveRow
	{
		$this->find($id)->update($data); //Ak nieco opravil tak true inak(nema co opravit) false
		return $this->find($id);
	}

	/** Funkcia pridava alebo aktualizuje v DB podla toho, ci je zadané ID */
	public function save(mixed $id, iterable $data, bool $return_as_array = false): ActiveRow|array|null
	{
		$_tmp = (isset($id) && $id) ? $this->oprav($id, $data) : $this->add($data);
		return ($return_as_array && $_tmp !== null) ? $_tmp->toArray() : $_tmp;
	}

	/**
	 * Zmaze v tabulke zaznam s danym id
	 * @param mixed $id primary key
	 * @return int return number of affected rows */
	public function zmaz($id): int
	{
		return isset($id) ? $this->find($id)->delete() : 0;
	}

	public function formatDateTimeValue(mixed $value, string $format = 'd.m.Y H:i:s'): ?string
	{
		if ($value === null) {
			return null;
		}

		if ($value instanceof \DateTimeInterface) {
			return $value->format($format);
		}

		return (string) $value;
	}
}
