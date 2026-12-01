<?php

namespace App;

class Application extends \Illuminate\Foundation\Application
{
    public function registerAppAliases(): void
    {
        foreach (['config' => [Environment::class, \Illuminate\Config\Repository::class]] as $key => $aliases) {
            foreach ($aliases as $alias) {
                $this->alias($key, $alias);
            }
        }
    }
}
