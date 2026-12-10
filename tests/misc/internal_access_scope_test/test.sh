#!/usr/bin/env bash
# This tests internal_access_scope => 'package' with the composer.json and vendor/composer/installed.json of this folder,
# and internal_access_ignored_directory_list with both values of internal_access_scope.
if [ ! -d expected  ]; then
	echo "Error: must run this script from tests/misc/internal_access_scope_test folder" 1>&2
	exit 1
fi
for path in $(echo expected/*.php.expected | LC_ALL=C sort); do cat $path; done > expected/all_output.expected
if [[ $? != 0 ]]; then
	echo "Failed to concatenate test cases" 1>&2
	exit 1
fi
EXIT_CODE=0
# Each run: the config file, the expected output and the actual output
for RUN in \
	".phan/config.php expected/all_output.expected all_output.actual" \
	".phan/config_ignored_directory.php expected/ignored_directory.expected all_output.ignored_directory.actual" \
	".phan/config_ignored_directory_namespace.php expected/ignored_directory_namespace.expected all_output.ignored_directory_namespace.actual"
do
	read -r CONFIG_PATH EXPECTED_PATH ACTUAL_PATH <<< "$RUN"
	echo "Running phan with $CONFIG_PATH in '$PWD' ..."
	rm -f $ACTUAL_PATH || exit 1
	../../../phan -k $CONFIG_PATH --output-mode pylint | tee $ACTUAL_PATH
	# diff returns a non-zero exit code if files differ or are missing
	echo
	echo "Comparing the output:"
	sed -i -e 's/src\\/src\//g' $ACTUAL_PATH
	if diff $EXPECTED_PATH $ACTUAL_PATH; then
		echo "Files $EXPECTED_PATH and output $ACTUAL_PATH are identical"
		rm $ACTUAL_PATH
	else
		EXIT_CODE=1
	fi
done
exit $EXIT_CODE
