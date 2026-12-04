#!/usr/bin/env bash
# Tests LaravelPlugin on small Laravel projects that use the minimal framework stand-in in framework/:
# - merge: config/app.php merges its aliases into Facade::defaultAliases() and forgets one, two guards, package aliases (composer.json vendor-dir and dont-discover)
# - literal: a literal 'aliases' array in config/app.php, a user model that is not known statically
# - absent: no config/app.php or config/auth.php (the framework's base configuration)
# - legacy: the bootstrap/app.php of Laravel 10 (new Application(...)) and no 'aliases' in config/app.php (the base configuration is still merged)
# - custom: its own Application subclass that rebinds a core container key, no config files and no Laravel 11+ bootstrap
# - notlaravel: the plugin is enabled for a project without laravel/framework
# - unresolved: config/app.php and config/auth.php exist but cannot be read statically (the base configuration is not used)
# - eloquent: Eloquent models (calls forwarded to the query builder, local scopes, relation properties)
# - eloquent10: Eloquent of Laravel 10 and older (framework10/: not generic), which the plugin leaves alone
if [ ! -d framework  ]; then
	echo "Error: must run this script from tests/laravel_plugin_test folder" 1>&2
	exit 1
fi
EXIT_CODE=0
for project in absent custom eloquent eloquent10 legacy literal merge notlaravel unresolved; do
	echo "Running phan in '$PWD/$project' ..."
	EXPECTED_PATH=expected/all_output.expected
	ACTUAL_PATH=all_output.actual
	DEBUG_PATH=all_output.debug
	(
		cd "$project" || exit 1
		rm -f $ACTUAL_PATH $DEBUG_PATH
		# The plugin catches the exceptions of its own code (the call keeps its type); with PHAN_DEBUG_LARAVEL_PLUGIN it prints them
		# ("LaravelPlugin: failed ..."), which fails the test
		PHAN_DEBUG_LARAVEL_PLUGIN=1 ../../../phan --no-progress-bar 2> $DEBUG_PATH | tee $ACTUAL_PATH
		if grep 'LaravelPlugin: failed' $DEBUG_PATH; then
			echo "The plugin caught an exception of its own code (see above)"
			exit 1
		fi
		rm -f $DEBUG_PATH
		sed -i -e 's/src\\/src\//g' $ACTUAL_PATH
		echo
		echo "Comparing the output:"
		if diff $EXPECTED_PATH $ACTUAL_PATH; then
			echo "Files $project/$EXPECTED_PATH and output $project/$ACTUAL_PATH are identical"
			rm $ACTUAL_PATH
		else
			exit 1
		fi
	) || EXIT_CODE=1
done
exit $EXIT_CODE
