<?php
// xdebug_info() takes an optional category since Xdebug 3.1
var_dump(xdebug_info(), xdebug_info('mode'), xdebug_info('mode', 2));
