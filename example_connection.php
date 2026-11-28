<?php

include("db.php");
try {
	$db = new DeutscheBahn();
	$from = $db->getStationByName('Hannover Hbf')[0];
	$to = $db->getStationByName('Langenforther Platz')[0];
	foreach ($from->getConnectionDeparture($to) as $connection) {
		print($connection->getDeparture()->format("H:i")." - ".$connection->getArrival()->format("H:i")."\t".$connection->getTransfers()." Umstiege\n");
		foreach ($connection->getSections() as $section) {
			print("\t".$section->getDeparture()->format("H:i")."\t".($section->isWalk() ? "Fußweg" : $section->getProductShort()." ".$section->getLine())."\t".$section->getOrigin()." -> ".$section->getDestination()."\n");
		}
	}
} catch (\Throwable $e) {
	fwrite(STDERR, $e->getMessage()."\n");
	exit(1);
}
