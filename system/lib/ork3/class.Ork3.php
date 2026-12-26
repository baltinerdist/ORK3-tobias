<?php

class Ork3 {
	var $db;
	var $log;
	var $namespace;
	var $endpoint;

	static $Lib; //= $GLOBALS['ORK3_SYSTEM'];

	public function __construct() {
		global $DB;
		global $LOG;
		$this->log = $LOG;
		$this->db = $DB;
		$this->namespace = ORK3_SERVICE_URL . get_class($this).'/'.get_class($this).'Service.php?wsdl';
	}

	/** @return list<array<string, mixed>> a SELECT as rows; [] when it fails, too */
	protected function rows(string $sql): array {
		$this->db->Clear();
		$rs = $this->db->DataSet($sql);
		$rows = [];
		while ($rs && $rs->Next()) {
			$rows[] = (array) $rs->CurrentFieldSet();
		}
		return $rows;
	}

	/** Run a write with $fields bound to its :names. False when it fails, which Execute() would hide. */
	protected function write(string $sql, array $fields = []): bool {
		$this->db->Clear();
		foreach ($fields as $name => $value) {
			$this->db->$name = $value;
		}
		$ok = $this->db->ExecuteChecked($sql);
		$this->db->Clear();
		return (bool) $ok;
	}

	/** @param array<string, mixed> $fields column => value; a null is saved, which Yapo's save() leaves out */
	protected function insertInto(string $table, array $fields): bool {
		$names = array_keys($fields);
		return $this->write('INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ')', $fields);
	}

	/**
	 * @param array<string, mixed> $fields as for insertInto()
	 * @param string $where SQL, built from ints only
	 */
	protected function updateRow(string $table, array $fields, string $where): bool {
		$set = implode(', ', array_map(fn ($name) => "$name = :$name", array_keys($fields)));
		return $this->write('UPDATE ' . DB_PREFIX . "$table SET $set WHERE $where", $fields);
	}

	/**
	 * Save everything $work writes, or nothing. $work returns false to give up; anything it
	 * throws counts as that too. Joins a transaction that is already open.
	 */
	protected function together(callable $work): bool {
		$this->db->BeginTrans();
		try {
			if ($work() !== false) {
				return (bool) $this->db->CommitTrans();
			}
		} catch (Throwable $e) {
			logtrace('Rolled back: ' . $e->getMessage(), null);
		}
		$this->db->RollbackTrans();
		return false;
	}
}

class Ork3LibContainer {
	public function __construct() {
	
	}
	
	public function __set($name, $value) {
		$this->$name = $value;
	}
}

?>