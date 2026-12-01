<?php

namespace Illuminate\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;

class SessionGuard implements StatefulGuard
{
    /** @var ?Authenticatable */
    protected $user = null;

    public function check()
    {
        return $this->user !== null;
    }

    /**
     * Get the currently authenticated user.
     *
     * @return \Illuminate\Contracts\Auth\Authenticatable|null
     */
    public function user()
    {
        return $this->user;
    }

    public function id()
    {
        return null;
    }

    public function login(Authenticatable $user)
    {
        $this->user = $user;
    }
}
