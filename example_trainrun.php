<?php

include("db.php");
try {
	$db = new DeutscheBahn();
	$journey = $db->getStationByName('Hannover Hbf')[0]->getDepartures(10)[0];
	$run = $journey->getTrainRun();
	print($run->getProductShort()." ".$run->getLine()." nach ".$run->getDirection()." (".$run->getOperator().")\n");
	foreach ($run->getStops() as $stop) {
		$dep = $stop->getRealDeparture() ?? $stop->getRealArrival();
		print($dep->format("H:i")."\tGl. ".$stop->getPlatform()."\t".$stop->getName().($stop->isCancelled() ? " (entfällt)" : "")."\n");
	}
} catch (\Throwable $e) {
	fwrite(STDERR, $e->getMessage()."\n");
	exit(1);
}
