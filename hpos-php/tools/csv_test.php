<?php
declare(strict_types=1);

use App\Core\Csv;

require dirname(__DIR__) . '/app/Core/Csv.php';

$cases = 0;
foreach (["=1+1", "+A1", "-A1", "@SUM(A1)", "\tA", "\rA", "\nA", "  =A1", "\u{FEFF}+1"] as $text) {
    if (Csv::cell($text) !== "'" . $text) {
        throw new RuntimeException('Spreadsheet instruction left active');
    }
    ++$cases;
}
foreach ([null, 0, -1, '-236.00', 'R-01', '2+2', 'Himalaya Plast'] as $value) {
    if (Csv::cell($value) !== $value) {
        throw new RuntimeException('Ordinary value changed');
    }
    ++$cases;
}
echo "$cases passed, 0 failed\n";
