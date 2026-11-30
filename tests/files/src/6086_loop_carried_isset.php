<?php
// isset() of a variable that the loop assigns (and that is not assigned yet on this path) treats it like a variable
// that does not exist, as before loop-carried variables were tracked.
namespace NS6086;

class Sub { public int $courseid = 0; }
class Course { public int $id = 0; }

function getCourse(): Course { return new Course(); }

/** @param Sub[] $rows */
function correlated(array $rows): void {
    foreach ($rows as $sub) {
        if ((!isset($course) || $course->id !== $sub->courseid) && $sub->courseid !== 0) {
            $course = getCourse();
        }
        if ($sub->courseid === 0) {
            continue;
        }
        echo $course->id;  // $course is set when courseid is not 0 (Phan can't relate the conditions)
    }
}
