<?php
// Reported in both orders of analysis (6134_assign.php assigns a string to these properties)
function check6134(string $hash): bool { return $hash !== ''; }
final class Reader6134 {
    public function read(User6134 $user): bool {
        return check6134($user->magic) && check6134($user->password);
    }
    public function readChecked(User6134 $user): bool {
        return $user->password !== null && check6134($user->password);
    }
}
