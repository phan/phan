<?php

namespace Illuminate\Contracts\Auth;

interface Authenticatable
{
    /** @return mixed */
    public function getAuthIdentifier();
}
