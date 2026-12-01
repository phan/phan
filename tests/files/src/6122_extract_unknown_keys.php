<?php
// extract() of an array whose keys Phan doesn't know may define variables of any name in that scope.
class ExtractUnknownKeys6122 {
    public function plainArray(array $params) {
        echo $before;  // still undeclared: read before extract()
        extract($params);
        return $dateFrom;
    }

    /** @param array<string,int> $params */
    public function genericArray(array $params) {
        if (!isset($params['x'])) {
            $y = 'x';
        }
        extract($params);
        echo $y;  // may have been defined by extract()
        $this->takesArray($dateFrom);  // the type of an extracted variable is the array's value type
        return $dateFrom;
    }

    public function untyped($params) {
        extract($params, EXTR_PREFIX_ALL, 'p');
        return $p_dateFrom;
    }

    public function ifExists(array $params) {
        extract($params, EXTR_IF_EXISTS);  // only overwrites existing variables
        return $dateFrom;
    }

    /** @param array{a:int} $params */
    public function knownShape(array $params) {
        extract($params);
        return $a + $dateFrom;  // keys are known: $dateFrom is undeclared
    }

    public function inBranch(array $params) {
        if (rand(0, 1)) {
            extract($params);
        }
        $g = function () {
            return $dateFrom;  // other scope: undeclared
        };
        return $dateFrom . $g();
    }

    public function otherMethod() {
        return $dateFrom;
    }

    /** @param array<int,string> $values */
    public function takesArray(array $values): void {
        var_dump($values);
    }
}
function extract_unknown_keys_6122(?array $params) {
    extract($params);
    return $dateFrom;
}
