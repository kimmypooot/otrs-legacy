<?php
function otrsAccessibleLocations(string $sessionType): array
{
    static $groups = [
        'lfoi'  => ['lfoi', 'lfoii'],
        'lfoii' => ['lfoi', 'lfoii'],
    ];
    $sessionType = strtolower($sessionType);
    return $groups[$sessionType] ?? [$sessionType];
}

function otrsLocationFilterClause(string $column, array $locations, string $paramPrefix = 'loc'): array
{
    $placeholders = [];
    $params = [];
    foreach (array_values($locations) as $i => $loc) {
        $key = ":{$paramPrefix}{$i}";
        $placeholders[] = "UPPER($key)";
        $params[$key] = $loc;
    }
    return [
        'sql'    => "UPPER($column) IN (" . implode(',', $placeholders) . ')',
        'params' => $params,
    ];
}
