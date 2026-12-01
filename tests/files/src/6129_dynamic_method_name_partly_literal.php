<?php
// A method name that may be any string (`''|string`) is not checked as the literal ''.
final class Str6129 {
    /**
     * @param string $value
     * @return ($value is '' ? '' : string)
     */
    public static function camel($value) { return lcfirst($value); }
}
final class M6129 {
    public function getBar(): int { return 2; }
    public function viaClass(string $key): mixed {
        $method = 'get' . Str6129::camel($key);
        $this->$method();
        return $this->{Str6129::camel($key)}();
    }
    public function literal(): mixed {
        $method = 'getMissing';
        return $this->$method();  // still reported
    }
}
