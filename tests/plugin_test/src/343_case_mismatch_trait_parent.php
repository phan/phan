<?php

namespace NS343;

trait DeletesMany
{
    public function deleteMany(array $keys): int
    {
        // The reference to parent in a trait must not stop the analysis of the assignment.
        $count = parent::deleteMany($keys);
        return $count;
    }
}
