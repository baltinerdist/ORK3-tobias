<?php

class Controller_Atlas extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        $this->Map = new APIModel('Map');
    }

    public function index($action = null)
    {
        $this->data[ 'page_title' ] = "Amtgard Atlas";
        $this->data['Parks'] = $this->Map->GetParkLocations(array('KingdomId' => $kingdom_id));
        $this->data['ParkPlayerCounts'] = $this->Map->GetParkPlayerCounts();
        $this->data['HasDriveTimes'] = Ork3::$Lib->drivetime->has_areas();
        // Search snippet + link card (default.theme reuses og description for
        // <meta name=description>); without it the Atlas shared the generic
        // site-wide line.
        $this->data['og'] = array(
            'title'       => 'Amtgard Atlas — Find a Chapter',
            'url'         => UIR . 'Atlas',
            'description' => 'Interactive atlas of Amtgard LARP chapters worldwide — find a chapter near you by map, kingdom, or meeting day.',
        );
    }

    /** The Atlas with drive gaps on and a pin in every sizeable city inside them. */
    public function targeting()
    {
        $this->index();
        $this->data['page_title'] = 'Chapter Targeting';
        $this->data['Targets'] = $this->data['HasDriveTimes'] ? Ork3::$Lib->chaptertarget->targets() : array();
        $this->data['og'] = array(
            'title'       => 'Chapter Targeting — Amtgard',
            'url'         => UIR . 'Atlas/targeting',
            'description' => 'Cities of over ' . number_format(ChapterTarget::MIN_POPULATION) . ' people with no Amtgard park within a '
                . DriveTime::MINUTES . '-minute drive.',
        );
    }

    /** JSON: drive area per park, for the drive gaps layer. Public, like the map. */
    public function drivetimes()
    {
        header('Content-Type: application/json');
        $areas = Ork3::$Lib->drivetime->areas_json();
        header('Cache-Control: ' . ($areas === '{}' ? 'no-store' : 'public, max-age=3600'));
        echo '{"status":0,"areas":' . $areas . '}';
        exit;
    }

    public function map($kingdom_id = null)
    {
        $this->data['Parks'] = $this->Map->GetParkLocations(array('KingdomId' => $kingdom_id));
    }

}
