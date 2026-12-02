<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../api/assets/conn/db.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

$input = 'C:\\Users\\manish_k\\Downloads\\HMIS_Facility_Master_sheet_for_geo-tagging\\HMIS Master Facility List (HSC to DH) adted 25_11_26.xlsx';
$output = __DIR__ . '/../outputs/missing_hmis_facilities.csv';

if (!is_file($input)) {
    throw new RuntimeException("Input workbook not found: {$input}");
}

$ninInDatabase = [];
$result = $con->query('SELECT NIN_no FROM facilities WHERE NIN_no IS NOT NULL');
while ($row = $result->fetch_assoc()) {
    $ninInDatabase[(string) $row['NIN_no']] = true;
}

$reader = IOFactory::createReaderForFile($input);
$reader->setReadDataOnly(true);
$spreadsheet = $reader->load($input);
$sheet = $spreadsheet->getActiveSheet();

$headers = [];
foreach ($sheet->getRowIterator(2, 2) as $row) {
    foreach ($row->getCellIterator() as $cell) {
        $headers[] = trim((string) $cell->getValue());
    }
}

$handle = fopen($output, 'wb');
if ($handle === false) {
    throw new RuntimeException("Unable to write {$output}");
}
fwrite($handle, "\xEF\xBB\xBF");
fputcsv($handle, $headers);

$sourceNins = [];
$missing = 0;
$blankNins = 0;
$sourceRows = 0;
for ($rowNumber = 3; $rowNumber <= $sheet->getHighestDataRow(); $rowNumber++) {
    $values = [];
    for ($column = 1; $column <= count($headers); $column++) {
        $value = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $rowNumber)->getValue();
        $values[] = $value === null ? '' : (string) $value;
    }

    if (implode('', $values) === '') {
        continue;
    }
    $sourceRows++;
    $nin = trim($values[7] ?? '');
    if ($nin === '') {
        $blankNins++;
        continue;
    }
    $sourceNins[$nin] = true;
    if (!isset($ninInDatabase[$nin])) {
        fputcsv($handle, $values);
        $missing++;
    }
}
fclose($handle);

printf(
    "source_rows=%d\nsource_unique_nins=%d\nsource_blank_nins=%d\ndatabase_nins=%d\nmissing_rows=%d\noutput=%s\n",
    $sourceRows,
    count($sourceNins),
    $blankNins,
    count($ninInDatabase),
    $missing,
    $output
);
