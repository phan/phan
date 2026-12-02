#!/usr/bin/env bash
# The fixture suite of MagicMethodCapability: a test plugin knows the method of every call on a class named Magic*
# that PHP sends to __call() or __callStatic().
EXPECTED_PATH=expected/all_output.expected
ACTUAL_PATH=all_output.actual
if [ ! -d expected  ]; then
	echo "Error: must run this script from tests/magic_method_test folder" 1>&2
	exit 1
fi
echo "Running phan in '$PWD' ..."
rm -f $ACTUAL_PATH
../../phan --no-progress-bar | tee $ACTUAL_PATH
sed -i -e 's/src\\/src\//g' $ACTUAL_PATH
echo
echo "Comparing the output:"
if diff $EXPECTED_PATH $ACTUAL_PATH; then
	echo "Files $EXPECTED_PATH and output $ACTUAL_PATH are identical"
	rm $ACTUAL_PATH
	exit 0
fi
exit 1
