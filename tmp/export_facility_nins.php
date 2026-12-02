<?php

declare(strict_types=1);

require __DIR__ . '/../api/assets/conn/db.php';

$output = __DIR__ . '/facility_nins.txt';
$handle = fopen($output, 'wb');
if ($handle === false) {
    throw new RuntimeException("Unable to write {$output}");
}

$result = $con->query('SELECT NIN_no FROM facilities WHERE NIN_no IS NOT NULL');
while ($row = $result->fetch_assoc()) {
    fwrite($handle, $row['NIN_no'] . "\n");
}
fclose($handle);
