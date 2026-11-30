<?php
namespace NS6080;

class Application
{
    public static function make(string $name): object
    {
        return new \stdClass();
    }
}

function use_aliases(): void
{
    \Core6080::make('x');
    $app = new \App6080();
    var_export($app instanceof \Core6080);
    \Dynamic6080::make('y');
    \Missing6080::make('z');
    \Broken6080::make('w');
}
