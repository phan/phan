<?php
/**
 * @param array<string,string> $status
 * @return array<string,string>
 */
function test336(array $status): array {
    return [...$status, 'health' => 'x'];
}

function test336b(): array {
    return [1, 'k' => 2];  // still reported
}
var_export(test336(['a' => 'b']));
var_export(test336b());
