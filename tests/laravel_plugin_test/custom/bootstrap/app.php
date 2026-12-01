<?php

// Application::configure() is not called (a comment does not count):
// return Application::configure(basePath: dirname(__DIR__))->create();
return new App\Application(dirname(__DIR__));
