<?php

class Map extends Ork3 {

	public function __construct() {
		parent::__construct();
        $this->park = new yapo($this->db, DB_PREFIX . 'park');
	}
	
  public function Geocode($request) {
    return $this->_geocode_thunk(Common::Geocode( $request['address'], $request['$city'], $request['$state'], $request['$postal_code'] ));
    
  }
  
  private function _geocode_thunk($geocode) {
 		$geocode[ 'Geocode' ] = json_decode( $geocode[ 'Geocode' ] );
    $geocode[ 'Location' ] = json_decode( $geocode[ 'Location' ] );
    return $geocode;
  }
  
	public function GetParkLocations($request) {
				$key = Ork3::$Lib->ghettocache->key($request); 
				if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 300)) !== false)
					return $cache;
		
        $this->park->clear();
        $this->park->active = 'Active';
        $locations = array();
        if (valid_id($request['KingdomId'])) {
            $this->park->kingdom_id = $request['KingdomId'];
        }
        $kingdoms = Ork3::$Lib->kingdom->GetKingdoms(array());
        if ($this->park->find()) do {
            $locations[] = array(
                    'Location' => $this->park->location,
                    'ParkId' => $this->park->park_id,
                    'Directions' => $this->park->directions,
                    'Description' => $this->park->description,
                    'HasHeraldry' => $this->park->has_heraldry,
                    'Name' => $this->park->name,
                    'KingdomId' => $this->park->kingdom_id,
                    'KingdomName' => $kingdoms['Kingdoms'][$this->park->kingdom_id]['KingdomName'],
                    'KingdomColor' => $kingdoms['Kingdoms'][$this->park->kingdom_id]['KingdomColor'],
                    'ParentKingdomId' => (int)($kingdoms['Kingdoms'][$this->park->kingdom_id]['ParentKingdomId'] ?? 0),
                    'City' => $this->park->city,
                    'Province' => $this->park->province,
                );
        } while ($this->park->next());
				return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, array('Parks'=>$locations));
	}

    /**
     * Distinct players who signed in, in person, at each active park in the
     * last 12 months: [park_id => count]. Feeds the Atlas density layer.
     *
     * Event sign-ins are left out because an event is rarely held at its host
     * park's own field. A player who visits two parks counts once at each.
     * Takes no $request on purpose: that keeps it off the public JSON gateway.
     */
    public function GetParkPlayerCounts(): array
    {
        $cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, 'all', 21600);
        if (is_array($cached)) {
            return $cached;
        }

        $sql = "SELECT a.park_id, COUNT(DISTINCT a.mundane_id) AS players
            FROM " . DB_PREFIX . "attendance a
            INNER JOIN " . DB_PREFIX . "park p ON p.park_id = a.park_id AND p.active = 'Active'
            WHERE a.date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND a.date <= CURDATE()
                AND a.mundane_id > 0 AND a.event_id = 0 AND " . Attendance::TypePredicate('in_person') . "
            GROUP BY a.park_id";
        $this->db->Clear();
        $rows = $this->db->DataSet($sql);
        $counts = [];
        if ($rows && $rows->Size() > 0) {
            while ($rows->Next()) {
                $counts[(int) $rows->park_id] = (int) $rows->players;
            }
        }

        // A failed query reads as no rows, so never keep an empty answer.
        return $counts === [] ? [] : Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, 'all', $counts);
    }
}

?>