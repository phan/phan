<?php
// With ignore_undeclared_variables_in_global_scope, writes through a variable that the including file may have defined are not reported in the global scope
$graph_params002->scale_min = 0;
$graph_params002->base = 1000;
$port_stats002['a']['ifAlias'] = 'x';
$totals002['k'] .= 'x';
$total002 += 1;
echo $port_stats002['a']['ifAlias'], $total002;
function global_writes_in_function002(): void {
    // still reported in a function
    $graph_params->scale_min = 0;
    $port_stats['a']['ifAlias'] = 'x';
    $total += 1;
}
// The old value of the variable is unknown, not null
$flags002 |= 1;
$list002 += ['a' => 1];
