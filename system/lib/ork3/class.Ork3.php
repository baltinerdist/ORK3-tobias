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