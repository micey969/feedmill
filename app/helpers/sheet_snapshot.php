<?php

function mixingSheetSnapshot(array $sheet, array $usage): string
{
  return hash('sha256', json_encode([
    $sheet['formula_id'], $sheet['miller_user_id'], $sheet['note'], $sheet['date_time'],
    $sheet['required_production_tons'], $sheet['batch_configuration_tons'],
    $sheet['calculated_bags_produced'], $sheet['actual_bags_produced'],
    $sheet['variance_bags_produced'], $sheet['last_modified'],
    array_map(static fn($row) => [
      $row['ingredients_id'], $row['calculated_per_batch_used_kgs'],
      $row['calculated_total_used_kgs'], $row['actual_total_used_kgs'], $row['total_variance_kgs'],
    ], $usage),
  ]));
}
