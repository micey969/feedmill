<?php
require_once __DIR__ . '/../app/helpers/person_name.php';

$validNames = [
    'Jane Doe',
    'Jean-Luc',
    "O'Neill",
    "O\u{2019}Neill",
    "\u{00C9}lodie Gar\u{00E7}on",
    "Jose\u{0301}",
];
$invalidNames = ['', '  ', "'-", 'Jane2', 'Jane@Doe', "\xFF"];

foreach ($validNames as $name) {
    if (!isValidPersonName($name)) {
        throw new RuntimeException('Valid name was rejected: ' . $name);
    }
}
foreach ($invalidNames as $name) {
    if (isValidPersonName($name)) {
        throw new RuntimeException('Invalid name was accepted: ' . $name);
    }
}
if (formatPersonName('jANE dOE') !== 'Jane Doe') {
    throw new RuntimeException('Existing ASCII capitalization behavior changed.');
}
foreach (array_slice($validNames, 1) as $name) {
    if (formatPersonName($name) !== $name) {
        throw new RuntimeException('Name capitalization was not preserved: ' . $name);
    }
}
echo "Person name validation passed.\n";
