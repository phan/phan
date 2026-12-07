<?php

namespace NS6226;

class Item {
    public function tag(): string {
        return 'x';
    }
}

class Repo {
    /**
     * @param string $name
     * @param array $params
     * @return mixed
     */
    public function __call($name, $params) {
        return new Item();
    }

    public function findThing($a, $b) {
        if (empty($a)) {
            return null;
        }
        return $this->findByOther($a, $b);
    }

    public function findLater() {
        if (rand(0, 1)) {
            return (new Later())->load();
        }
        return null;
    }

    public function alwaysNull() {
        if (rand(0, 1)) {
            return null;
        }
        return null;
    }
}

function unknown_or_null(array $a) {
    if (!$a) {
        return null;
    }
    return $a['item'];
}

function only_null() {
    return null;
}

function test(Repo $r, array $a): void {
    // Not proven to be null: the other return has an unknown type.
    echo $r->findThing(1, 2)->tag();
    echo $r->findLater()->tag();
    echo unknown_or_null($a)->tag();
    $x = $r->findThing(1, 2);
    '@phan-debug-var $x';
    // Proven to be null.
    echo $r->alwaysNull()->tag();
    echo only_null()->tag();
}

class Later {
    public function load() {
        return new Item();
    }
}

class Kid extends Parent6226 {
}

function test_inherited(Kid $k): void {
    // The inherited method is analyzed as the method of the class that declares it, later in this file.
    echo $k->findThing(1, 2)->tag();
}

class Parent6226 {
    /**
     * @param string $name
     * @param array $params
     * @return mixed
     */
    public function __call($name, $params) {
        return new Item();
    }

    public function findThing($a, $b) {
        if (empty($a)) {
            return null;
        }
        return $this->findByOther($a, $b);
    }
}
