<?php

class DeutscheBahnApiException extends \RuntimeException {}

trait DeutscheBahnApiRequest {
	/*
	* Build and run a curl request against the DB API and decode its JSON
	* response, or throw DeutscheBahnApiException if the request failed,
	* returned a non-2xx status, or the body wasn't valid JSON.
	* $postFields triggers a POST when given, otherwise a GET is sent.
	* $headers only needs to carry request-specific headers (Content-Type,
	* Accept); User-Agent and X-Correlation-ID are the same for every call
	* and get added automatically.
	*/
	private function requestJson($url, array $headers, $postFields = null) {
		$headers = array_merge(
			Array(
				"User-Agent: DBNavigator/iOS/26.12.1",
				"X-Correlation-ID: FOO",
			),
			$headers
		);

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		// OpenSSL >= 3.5 offers a post-quantum key share by default, which the
		// API blocks (HTTP 452 OPS_BLOCKED); restrict to the classic curves.
		if (defined('CURLOPT_SSL_EC_CURVES')) {
			curl_setopt($ch, CURLOPT_SSL_EC_CURVES, 'X25519:P-256:P-384');
		}
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 10);
		if ($postFields !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
		}

		// Verbose curl log (TLS handshake, headers) via error_log(); enable with
		// define('DBAPI_DEBUG', true) before including this file or env DBAPI_DEBUG=1.
		$debug = (defined('DBAPI_DEBUG') && DBAPI_DEBUG) || getenv('DBAPI_DEBUG');
		if ($debug) {
			$log = fopen('php://temp', 'w+');
			curl_setopt($ch, CURLOPT_VERBOSE, true);
			curl_setopt($ch, CURLOPT_STDERR, $log);
		}

		$ret = curl_exec($ch);
		$curlError = curl_error($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

		if ($debug) {
			rewind($log);
			error_log("DBAPI curl $url\n" . ($postFields !== null ? "body: $postFields\n" : "") . stream_get_contents($log)
				. "libcurl " . curl_version()['version'] . ", " . curl_version()['ssl_version'] . "\n"
				. "response: HTTP $httpCode " . substr((string)$ret, 0, 300));
			fclose($log);
		}

		if ($ret === false) {
			throw new DeutscheBahnApiException("DB API nicht erreichbar: $curlError");
		}
		if ($httpCode < 200 || $httpCode >= 300) {
			$body = trim(substr($ret, 0, 500));
			throw new DeutscheBahnApiException("DB API antwortete mit HTTP $httpCode" . ($body !== "" ? ": $body" : ""));
		}

		$json = json_decode($ret);
		if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
			throw new DeutscheBahnApiException("DB API lieferte ungültiges JSON: " . json_last_error_msg());
		}
		return $json;
	}

	/*
	* Name of a station by its EVA number, cached for the lifetime of the
	* process. Special services have no destination in the board, but the
	* zuglaufId contains the EVA number of the last (first for arrivals) stop.
	* Returns null if the lookup failed.
	*/
	private function stationNameByEva($eva) {
		static $names = Array();
		if (!isset($names[$eva])) {
			$headers = Array(
				"Accept: application/x.db.vendo.mob.location.v3+json",
			);
			try {
				$json = $this->requestJson("https://app.services-bahn.de/mob/location/details/".(int)$eva, $headers);
			} catch (DeutscheBahnApiException $e) {
				return null;
			}
			if (!isset($json->haltName) || !is_string($json->haltName)) {
				return null;
			}
			$names[$eva] = $json->haltName;
		}
		return $names[$eva];
	}

	/*
	* Fetch the full run of a train by its zuglaufId.
	*/
	private function fetchTrainRun($trainRunId) {
		if (!$trainRunId) {
			throw new DeutscheBahnApiException("Keine Zuglauf-ID vorhanden");
		}
		$headers = Array(
			"Accept: application/x.db.vendo.mob.zuglauf.v2+json",
		);
		return new DeutscheBahnTrainRun($this->requestJson("https://app.services-bahn.de/mob/zuglauf/".rawurlencode($trainRunId), $headers));
	}
}

class DeutscheBahnJourney {
	use DeutscheBahnApiRequest;

	private $time;
	private $realTime;
	private $delay;
	private $notes;
	private $platform;
	private $newPlatform;
	private $target;
	private $depStation;
	private $product;
	private $productShort;
	private $line;
	private $trainRunId;
	private $special;

	public function __construct($time, $realTime, $delay, $notes, $platform, $newPlatform, $depStation, $target, $product, $line, $trainRunId = NULL, $special = false) {
		$this->trainRunId   = $trainRunId;
		$this->special      = $special;
		$this->time         = $time;
		$this->realTime     = $realTime;
		$this->delay        = $delay;
		$this->notes        = $notes ?? Array();
		$this->platform     = $platform;
		$this->newPlatform  = $newPlatform;
		$this->depStation   = $depStation;
		$this->target       = $target;
		$this->product      = $product;
		// Split into type (leading letters) and number/line, with or without space: "STB 7", "RE60", "S5", "Bus S1"
		if (preg_match('/^(\p{L}+)\s*(.*)$/u', trim((string)$line), $m)) {
			$this->productShort = $m[1];
			$this->line         = $m[2];
		} else {
			$this->productShort = (string)$line;
			$this->line         = "";
		}
	}
	/*
	* Get arrival/departure as DateTime
	*/
	public function getTime() {
		return $this->time;
	}
	/*
	* Get real time arrival/departure as DateTime
	*/
	public function getRealTime() {
		return $this->realTime;
	}
	/*
	* Get delay as DateTimeInterface
	*/
	public function getDelay() {
		return $this->delay;
	}
	/*
	* Calculate delay in minutes
	*/
	public function getDelayNum() {
		return (int)$this->getDelay()->format("%H") * 60 + (int)$this->getDelay()->format("%I");
	}
	/*
	* Get notes like delay cause or outage
	*/
	public function getNotes() {
		return $this->notes;
	}
	/*
	* Get regular platform, '-' if no platforms are defined
	*/
	public function getPlatform() {
		return $this->platform;
	}
	/*
	* Check if platform is changed
	*/
	public function hasNewPlatform() {
		return !is_null($this->newPlatform);
	}
	/*
	* Get new Platform if available, null otherwise
	*/
	public function getNewPlatform() {
		return $this->newPlatform;
	}
	/*
	* Get service direction
	*/
	public function getTarget() {
		return $this->target;
	}
	/*
	* Get service direction
	*/
	public function getDirection() {
		return $this->target;
	}
	/*
	* Get Station, may differ from requested Station like ZOB or (U), but is directly associated
	*/
	public function getDepStation() {
		return $this->depStation;
	}
	/*
	* Get Generic Line Product e.g. STR/RE
	*/
	public function getProduct() {
		return $this->product;
	}
	/*
	* Get Line Product e.g. STB/FLX
	*/
	public function getProductShort() {
		return $this->productShort;
	}
	/*
	* Get Line Number e.g. 8
	*/
	public function getLine() {
		return $this->line;
	}
	/*
	* Full run of this train (all stops, notes, position) as DeutscheBahnTrainRun
	*/
	public function getTrainRun() {
		return $this->fetchTrainRun($this->trainRunId);
	}
	/*
	* Check, if service is a special service (replacement service, special trip),
	* different vehicles, times and reservations may not apply
	*/
	public function isSpecial() {
		return $this->special;
	}
	/*
	* Check, if service is cancelled
	*/
	public function isCancelled() {
		foreach ($this->notes as $note) {
			if (isset($note->text) && $note->text == "Halt entfällt") return 1;
		}
		return 0;
	}
}

class DeutscheBahnConnectionSection {
	use DeutscheBahnApiRequest;

	private $trainRunId;
	private $type;
	private $departure;
	private $arrival;
	private $realDeparture;
	private $realArrival;
	private $origin;
	private $destination;
	private $platform;
	private $newPlatform;
	private $product;
	private $productShort;
	private $line;
	private $direction;
	private $notes;
	private $stops;

	public function __construct($json) {
		$this->type = $json->typ;
		$this->trainRunId = isset($json->zuglaufId) ? $json->zuglaufId : NULL;
		$this->stops = isset($json->halte) ? $json->halte : Array();
		$first = count($this->stops) ? $this->stops[0] : $json;
		$last = count($this->stops) ? $this->stops[count($this->stops) - 1] : $json;

		$this->departure = new DateTime($json->abgangsDatum);
		$this->arrival = new DateTime($json->ankunftsDatum);
		$this->realDeparture = isset($first->ezAbgangsDatum) ? new DateTime($first->ezAbgangsDatum) : $this->departure;
		$this->realArrival = isset($last->ezAnkunftsDatum) ? new DateTime($last->ezAnkunftsDatum) : $this->arrival;
		$this->origin = isset($first->ort) ? $first->ort->name : (isset($json->abgangsOrt) ? $json->abgangsOrt->name : "-");
		$this->destination = isset($last->ort) ? $last->ort->name : (isset($json->ankunftsOrt) ? $json->ankunftsOrt->name : "-");
		$this->platform = isset($first->gleis) ? $first->gleis : '-';
		$this->newPlatform = isset($first->ezGleis) ? $first->ezGleis : NULL;
		$this->product = isset($json->produktGattung) ? $json->produktGattung : "";
		$this->direction = isset($json->richtung) ? $json->richtung : "-";
		$this->notes = isset($json->echtzeitNotizen) ? $json->echtzeitNotizen : Array();

		// Same type/number split as DeutscheBahnJourney
		$name = isset($json->mitteltext) ? trim((string)$json->mitteltext) : "";
		if (preg_match('/^(\p{L}+)\s*(.*)$/u', $name, $m)) {
			$this->productShort = $m[1];
			$this->line         = $m[2];
		} else {
			$this->productShort = $name;
			$this->line         = "";
		}
	}
	/*
	* FAHRZEUG for a ride, FUSSWEG for a walk between stations
	*/
	public function getType() {
		return $this->type;
	}
	public function isWalk() {
		return $this->type != "FAHRZEUG";
	}
	/*
	* Scheduled departure/arrival as DateTime
	*/
	public function getDeparture() {
		return $this->departure;
	}
	public function getArrival() {
		return $this->arrival;
	}
	/*
	* Real time departure/arrival as DateTime, scheduled time if no real time is available
	*/
	public function getRealDeparture() {
		return $this->realDeparture;
	}
	public function getRealArrival() {
		return $this->realArrival;
	}
	/*
	* Names of the first/last stop of this section
	*/
	public function getOrigin() {
		return $this->origin;
	}
	public function getDestination() {
		return $this->destination;
	}
	/*
	* Regular platform at departure, '-' if not defined
	*/
	public function getPlatform() {
		return $this->platform;
	}
	public function hasNewPlatform() {
		return !is_null($this->newPlatform);
	}
	public function getNewPlatform() {
		return $this->newPlatform;
	}
	/*
	* Generic product (STR/SBAHN/RB/BUS), type (STB/S/RE) and number as in DeutscheBahnJourney
	*/
	public function getProduct() {
		return $this->product;
	}
	public function getProductShort() {
		return $this->productShort;
	}
	public function getLine() {
		return $this->line;
	}
	public function getDirection() {
		return $this->direction;
	}
	public function getNotes() {
		return $this->notes;
	}
	/*
	* Full run of the train as DeutscheBahnTrainRun, not available for walks
	*/
	public function getTrainRun() {
		return $this->fetchTrainRun($this->trainRunId);
	}
	/*
	* All stops of this section as returned by the API
	*/
	public function getStops() {
		return $this->stops;
	}
}

class DeutscheBahnConnection {
	private $duration;
	private $transfers;
	private $notes;
	private $sections;

	public function __construct($json) {
		$this->duration = $json->reiseDauer;
		$this->transfers = $json->umstiegeAnzahl;
		$this->notes = isset($json->echtzeitNotizen) ? $json->echtzeitNotizen : Array();
		$this->sections = Array();
		foreach ($json->verbindungsAbschnitte as $jsonSection) {
			$this->sections[] = new DeutscheBahnConnectionSection($jsonSection);
		}
	}
	/*
	* Travel time in minutes
	*/
	public function getDuration() {
		return $this->duration;
	}
	public function getTransfers() {
		return $this->transfers;
	}
	public function getNotes() {
		return $this->notes;
	}
	/*
	* Rides and walks as DeutscheBahnConnectionSection
	*/
	public function getSections() {
		return $this->sections;
	}
	/*
	* Scheduled start/end of the whole connection as DateTime
	*/
	public function getDeparture() {
		return $this->sections[0]->getDeparture();
	}
	public function getArrival() {
		return $this->sections[count($this->sections) - 1]->getArrival();
	}
}

class DeutscheBahnTrainRunStop {
	private $name;
	private $station;
	private $arrival;
	private $departure;
	private $realArrival;
	private $realDeparture;
	private $platform;
	private $newPlatform;
	private $additional;
	private $notes;

	public function __construct($json) {
		$this->name          = $json->ort->name;
		$this->station       = $json->ort;
		$this->arrival       = isset($json->ankunftsDatum) ? new DateTime($json->ankunftsDatum) : NULL;
		$this->departure     = isset($json->abgangsDatum) ? new DateTime($json->abgangsDatum) : NULL;
		$this->realArrival   = isset($json->ezAnkunftsDatum) ? new DateTime($json->ezAnkunftsDatum) : $this->arrival;
		$this->realDeparture = isset($json->ezAbgangsDatum) ? new DateTime($json->ezAbgangsDatum) : $this->departure;
		$this->platform      = isset($json->gleis) ? $json->gleis : '-';
		$this->newPlatform   = isset($json->ezGleis) ? $json->ezGleis : NULL;
		$this->additional    = !empty($json->istZusatzhalt);
		$this->notes         = isset($json->echtzeitNotizen) ? $json->echtzeitNotizen : Array();
	}
	/*
	* Station name
	*/
	public function getName() {
		return $this->name;
	}
	/*
	* Station as returned by the API (locationId, evaNr, position)
	*/
	public function getStation() {
		return $this->station;
	}
	/*
	* Scheduled arrival/departure as DateTime, null at the first/last stop
	*/
	public function getArrival() {
		return $this->arrival;
	}
	public function getDeparture() {
		return $this->departure;
	}
	/*
	* Real time arrival/departure as DateTime, scheduled time if no real time is available
	*/
	public function getRealArrival() {
		return $this->realArrival;
	}
	public function getRealDeparture() {
		return $this->realDeparture;
	}
	/*
	* Regular platform, '-' if no platforms are defined
	*/
	public function getPlatform() {
		return $this->platform;
	}
	public function hasNewPlatform() {
		return !is_null($this->newPlatform);
	}
	public function getNewPlatform() {
		return $this->newPlatform;
	}
	/*
	* Stop not in the regular timetable
	*/
	public function isAdditional() {
		return $this->additional;
	}
	public function getNotes() {
		return $this->notes;
	}
	/*
	* Check, if the train does not stop here
	*/
	public function isCancelled() {
		foreach ($this->notes as $note) {
			if (isset($note->text) && $note->text == "Halt entfällt") return 1;
		}
		return 0;
	}
}

class DeutscheBahnTrainRun {
	private $date;
	private $product;
	private $productShort;
	private $line;
	private $direction;
	private $trainNumber;
	private $operator;
	private $position;
	private $schedule;
	private $notes;
	private $infoNotes;
	private $attributes;
	private $stops;

	public function __construct($json) {
		$this->date        = isset($json->reisetag) ? $json->reisetag : NULL;
		$this->product     = isset($json->produktGattung) ? $json->produktGattung : "";
		$this->direction   = isset($json->richtung) ? $json->richtung : "-";
		$this->trainNumber = isset($json->zugnummer) ? $json->zugnummer : "";
		$this->schedule    = isset($json->fahrplan) ? $json->fahrplan : NULL;
		$this->notes       = isset($json->echtzeitNotizen) ? $json->echtzeitNotizen : Array();
		$this->infoNotes   = isset($json->himNotizen) ? $json->himNotizen : Array();
		$this->attributes  = isset($json->attributNotizen) ? $json->attributNotizen : Array();
		$this->position    = (!empty($json->echtzeitPositionVorhanden) && isset($json->echtzeitposition)) ? $json->echtzeitposition : NULL;
		$this->operator    = isset($json->echtzeitposition->basisInformationen->headerAdministration->betreiberName)
			? $json->echtzeitposition->basisInformationen->headerAdministration->betreiberName : NULL;

		// Same type/number split as DeutscheBahnJourney
		$name = isset($json->mitteltext) ? trim((string)$json->mitteltext) : "";
		if (preg_match('/^(\p{L}+)\s*(.*)$/u', $name, $m)) {
			$this->productShort = $m[1];
			$this->line         = $m[2];
		} else {
			$this->productShort = $name;
			$this->line         = "";
		}

		$this->stops = Array();
		foreach (isset($json->halte) ? $json->halte : Array() as $jsonStop) {
			$this->stops[] = new DeutscheBahnTrainRunStop($jsonStop);
		}
	}
	/*
	* Travel day as Y-m-d
	*/
	public function getDate() {
		return $this->date;
	}
	/*
	* Generic product (STR/SBAHN/RB), type (STB/S/RE), number and direction as in DeutscheBahnJourney
	*/
	public function getProduct() {
		return $this->product;
	}
	public function getProductShort() {
		return $this->productShort;
	}
	public function getLine() {
		return $this->line;
	}
	public function getDirection() {
		return $this->direction;
	}
	/*
	* Train number, e.g. 34536
	*/
	public function getTrainNumber() {
		return $this->trainNumber;
	}
	/*
	* Operator name if known, null otherwise
	*/
	public function getOperator() {
		return $this->operator;
	}
	/*
	* Live position data as returned by the API, null if not available
	*/
	public function getPosition() {
		return $this->position;
	}
	public function hasPosition() {
		return !is_null($this->position);
	}
	/*
	* Operating days info (regulaererFahrplan, tageOhneFahrt) as returned by the API
	*/
	public function getSchedule() {
		return $this->schedule;
	}
	/*
	* Real time notes like delay cause or outage
	*/
	public function getNotes() {
		return $this->notes;
	}
	/*
	* Disruption and information messages for the run
	*/
	public function getInfoNotes() {
		return $this->infoNotes;
	}
	/*
	* Equipment/service notes like bicycle carriage
	*/
	public function getAttributes() {
		return $this->attributes;
	}
	/*
	* All stops as DeutscheBahnTrainRunStop
	*/
	public function getStops() {
		return $this->stops;
	}
}

class DeutscheBahnStation {
	use DeutscheBahnApiRequest;

	private $name;
	private $stationId;
	private $locationId;
	private $coordinates;
	private $locationType;
	private $products;
	private $evaNr;
	private $filter = Array("HOCHGESCHWINDIGKEITSZUEGE","INTERCITYUNDEUROCITYZUEGE","INTERREGIOUNDSCHNELLZUEGE","NAHVERKEHRSONSTIGEZUEGE","SBAHNEN","BUSSE","SCHIFFE","UBAHN","STRASSENBAHN","ANRUFPFLICHTIGEVERKEHRE");

	public function __construct($name, $stationId, $locationId, $coordinates, $products, $locationType, $evaNr) {
		$this->name = $name;
		$this->stationId = $stationId;
		$this->locationId = $locationId;
		$this->coordinates = $coordinates;
		$this->products = $products;
		$this->locationType = $locationType;
		$this->evaNr = $evaNr;
	}

	/*
	* Get Station Name
	*/
	public function getName() {
		return $this->name;
	}
	/*
	* Get Station Identifier
	*/
	public function getStationID() {
		return $this->stationId;
	}
	/*
	* Get Station Identifier, reverse compatibility
	*/
	public function getStationNumber() {
		return $this->locationId;
	}
	/*
	* Array of longitude and latitude
	*/
	public function getCoordinates() {
		return $this->coordinates;
	}
	/*
	* Only ST allowed
	*/
	public function getStationType() {
		return $this->locationType;
	}

	/*
	* Get services/products available at station, if queried by getStationByName
	*/
	public function getStationProducts() {
		return $this->products;
	}

	/*
	* Set filters for services.
	*/
	public function setFilter($ice = 1, $ic_ec = 0, $ir = 0, $re = 0, $s = 0, $bus = 0, $ship = 0, $u = 0, $str = 0, $ast = 0) {
		$filter = Array();
		if ($ice) $filter[] = "HOCHGESCHWINDIGKEITSZUEGE";
		if ($ic_ec) $filter[] = "INTERCITYUNDEUROCITYZUEGE";
		if ($ir) $filter[] = "INTERREGIOUNDSCHNELLZUEGE";
		if ($re) $filter[] ="NAHVERKEHRSONSTIGEZUEGE";
		if ($s) $filter[] ="SBAHNEN";
		if ($bus) $filter[] = "BUSSE";
		if ($ship) $filter[] = "SCHIFFE";
		if ($u) $filter[] = "UBAHN";
		if ($str) $filter[] = "STRASSENBAHN";
		if ($ast) $filter[] = "ANRUFPFLICHTIGEVERKEHRE";
		$this->filter = $filter;
	}

	/*
	* Make a location id usable for the connection search: drop the i=/p=/B=
	* parts and append the fixed B=1/p= values the app sends.
	*/
	private static function connectionLocationId($locationId) {
		$id = preg_replace('/@(?:i|p|B)=[^@]*/', '', str_replace("U=81", "U=80", $locationId));
		return rtrim($id, "@")."@B=1@p=1706553807@";
	}

	private function getConnections($dest, $date, $type) {
		if (is_null($date)) {
			$date = new DateTime();
		}
		if ($dest instanceof DeutscheBahnStation) {
			$dest = $dest->getStationNumber();
		}
		$headers = Array(
			"Content-Type: application/x.db.vendo.mob.verbindungssuche.v9+json",
			"Accept: application/x.db.vendo.mob.verbindungssuche.v9+json",
		);
		$req = Array(
			"reisendenProfil" => Array(
				"reisende" => Array(
					Array(
						"ermaessigungen" => Array("KEINE_ERMAESSIGUNG KLASSENLOS"),
						"reisendenTyp" => "ERWACHSENER"
					)
				)
			),
			"fahrverguenstigungen" => Array(
				"nurDeutschlandTicketVerbindungen" => false,
				"deutschlandTicketVorhanden" => false
			),
			"reservierungsKontingenteVorhanden" => false,
			"klasse" => "KLASSE_2",
			"einstiegsTypList" => Array("STANDARD"),
			"reiseHin" => Array(
				"wunsch" => Array(
					"economic" => false,
					"viaLocations" => Array(),
					"zielLocationId" => self::connectionLocationId($dest),
					"zeitWunsch" => Array(
						"zeitPunktArt" => $type,
						"reiseDatum" => $date->format("Y-m-d\TH:i:sP")
					),
					"verkehrsmittel" => Array("ALL"),
					"nurFahrbar" => false,
					"alternativeHalteBerechnung" => true,
					"abgangsLocationId" => self::connectionLocationId($this->locationId)
				)
			)
		);
		$response = $this->requestJson("https://app.services-bahn.de/mob/angebote/fahrplan", $headers, json_encode($req));
		if (!isset($response->verbindungen) || !is_array($response->verbindungen)) {
			throw new DeutscheBahnApiException("DB API lieferte unerwartete Antwortstruktur");
		}

		$connections = Array();
		foreach ($response->verbindungen as $jsonConnection) {
			$connections[] = new DeutscheBahnConnection($jsonConnection->verbindung);
		}
		return $connections;
	}

	/*
	* Connections from this station to $dest, departing at or after $date.
	* @param dest  DeutscheBahnStation or location id of the destination
	* @param date  DateTime, defaults to now
	* Returns an array of DeutscheBahnConnection. All transport types are
	* searched, setFilter() has no effect here.
	*/
	public function getConnectionDeparture($dest, $date = Null) {
		return $this->getConnections($dest, $date, "ABFAHRT");
	}
	/*
	* Connections from this station to $dest, arriving at or before $date.
	* Parameters as in getConnectionDeparture().
	*/
	public function getConnectionArrival($dest, $date = Null) {
		return $this->getConnections($dest, $date, "ANKUNFT");
	}

	/*
	* Query services at location
	*/
	public function getLocation() {
		$headers = Array(
			"Accept: application/x.db.vendo.mob.location.v3+json",
		);
		return $this->requestJson("https://app.services-bahn.de/mob/location/details/".$this->evaNr, $headers);
	}

	/*
	* @param type    ankunft|abfahrt
	* @param num     Unused, backwards compatibility, getting all departures within 1h by default
	* @param time    Time as H:i
	* @param date    Date as Y-m-d
	* @param target  Unused, backwards compatibility, cannot set direction
	*/
	private function getStationBoard($type, $num, $time, $date, $target) {
		$headers = Array(
			"Content-Type: application/x.db.vendo.mob.bahnhofstafeln.v2+json",
			"Accept: application/x.db.vendo.mob.bahnhofstafeln.v2+json",
		);
		$req = Array();
		if (is_null($date)) {
			$req['datum'] = date('Y-m-d');
		} else {
			$req['datum'] = $date;
		}
		if (is_null($date)) {
			$req['anfragezeit'] = date('H:i');
		} else {
			$req['anfragezeit'] = $time;
		}
		$req['ursprungsBahnhofId'] = $this->locationId;
		$req['verkehrsmittel'] = $this->filter;
		$json = json_encode($req);
		$response = $this->requestJson("https://app.services-bahn.de/mob/bahnhofstafel/".$type, $headers, $json);

		$field = $type == "ankunft" ? "bahnhofstafelAnkunftPositionen" : "bahnhofstafelAbfahrtPositionen";
		if (!isset($response->$field) || !is_array($response->$field)) {
			throw new DeutscheBahnApiException("DB API lieferte unerwartete Antwortstruktur");
		}
		$jsonJourneys = $response->$field;
		$journeys = Array();
		foreach ($jsonJourneys as $jsonJourney) {
			if ($type == "ankunft") {
				$t = new DateTime($jsonJourney->ankunftsDatum);
				if (isset($jsonJourney->ezAnkunftsDatum)) {
					$rt = new DateTime($jsonJourney->ezAnkunftsDatum);
				} else {
					$rt = $t;
				}
				// "abgangsOrt" is an object with locationId and name
				$dir = isset($jsonJourney->abgangsOrt->name) ? $jsonJourney->abgangsOrt->name : "";
			} else {
				$t = new DateTime($jsonJourney->abgangsDatum);
				if (isset($jsonJourney->ezAbgangsDatum)) {
					$rt = new DateTime($jsonJourney->ezAbgangsDatum);
				} else {
					$rt = $t;
				}
				$dir = isset($jsonJourney->richtung) ? $jsonJourney->richtung : "";
			}
			$del = date_diff($t, $rt);

			$special = isset($jsonJourney->produktGattungen) && $jsonJourney->produktGattungen == "ERSATZVERKEHR";
			foreach (isset($jsonJourney->echtzeitNotizen) ? $jsonJourney->echtzeitNotizen : Array() as $note) {
				// "<name>: Sonderfahrt" or "Ersatzfahrt für <number>" is the special service itself.
				// "Für <number> verkehrt Ersatzfahrt ..." only announces it on the regular, cancelled service.
				if (isset($note->text) && preg_match('/: Sonderfahrt$|^Ersatzfahrt f/', $note->text)) {
					$special = true;
				}
			}
			// Special services have no destination: take the EVA number of the last
			// stop (first for arrivals) from the zuglaufId and look up its name
			if ($dir === "" && isset($jsonJourney->zuglaufId)
				&& preg_match($type == "ankunft" ? '/#FR#(\d+)#/' : '/#TO#(\d+)#/', $jsonJourney->zuglaufId, $m)) {
				$name = $this->stationNameByEva($m[1]);
				if (!is_null($name)) {
					$dir = $name;
				}
			}
			if ($dir === "") {
				$dir = $special ? "Sonderfahrt" : "-";
			}
			$depStation = new DeutscheBahnStation(
				$jsonJourney->abfrageOrt->name,
				(isset($jsonJourney->abfrageOrt->stationId) ? $jsonJourney->abfrageOrt->stationId : -1),
				$jsonJourney->abfrageOrt->locationId,
				Array("longitude"=>-1,"latitude"=>-1),
				-1,
				"",
				0
			);
			//preg_match("/([a-zA-Z]+)\s*(\d*)#/", $att["PROD"], $m);
			//$prod = count($m) == 3 ? $m[1] : '-';
			//$line = count($m) == 3 ? $m[2] : '-';

			$journeys[] = new DeutscheBahnJourney(
				$t,
				$rt,
				$del,
				$jsonJourney->echtzeitNotizen,
				isset($jsonJourney->gleis) ? $jsonJourney->gleis : '-',
				isset($jsonJourney->ezGleis) ? $jsonJourney->ezGleis : NULL,
				$depStation,
				$dir,
				$jsonJourney->produktGattung,
				$jsonJourney->mitteltext,
				isset($jsonJourney->zuglaufId) ? $jsonJourney->zuglaufId : NULL,
				$special
			);
		}

		return $journeys;
	}

	/*
	* @param num     Unused, backwards compatibility, getting all departures within 1h by default
	* @param time    Time as H:i
	* @param date    Date as Y-m-d
	* @param target  Unused, backwards compatibility, cannot set direction
	*/
	public function getDepartures($num = NULL, $time = NULL, $date = NULL, $target = NULL) {
		return $this->getStationBoard("abfahrt", $num, $time, $date, $target);
	}
	/*
	* @param num     Unused, backwards compatibility, getting all departures within 1h by default
	* @param time    Time as H:i
	* @param date    Date as Y-m-d
	* @param target  Unused, backwards compatibility, cannot set direction
	*/
	public function getArrivals($num = NULL, $time = NULL, $date = NULL, $target = NULL) {
		return $this->getStationBoard("ankunft", $num, $time, $date, $target);
	}
}

class DeutscheBahn {
	use DeutscheBahnApiRequest;

	private function getStationJSON($json, $num) {
		$headers = Array(
			"Content-Type: application/x.db.vendo.mob.location.v3+json",
			"Accept: application/x.db.vendo.mob.location.v3+json",
		);
		$jsonStations = $this->requestJson("https://app.services-bahn.de/mob/location/search", $headers, $json);

		if (!is_array($jsonStations)) {
			throw new DeutscheBahnApiException("DB API lieferte unerwartete Antwortstruktur");
		}

		$stations = Array();
		foreach ($jsonStations as $jsonStation) {
			if ($jsonStation->locationType == "ST") {
				$stations[] = new DeutscheBahnStation(
					$jsonStation->name,
					(isset($jsonStation->stationId) ? $jsonStation->stationId : -1),
					$jsonStation->locationId,
					$jsonStation->coordinates,
					$jsonStation->products,
					$jsonStation->locationType,
					$jsonStation->evaNr
				);
			}
		}
		return $stations;
	}

	/*
	* @param name   Name of Station to query
	* @param num    Unused, backwards compatibility
	*/
	public function getStationByName($name, $num=1) {
		$json = json_encode(Array(
			"locationTypes" => Array(
				"ST"
			),
			"searchTerm" => $name
		));
		return $this->getStationJSON($json, $num);
	}
}
