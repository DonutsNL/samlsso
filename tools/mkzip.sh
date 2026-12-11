#!/bin/bash
#
#  ------------------------------------------------------------------------
#  samlSSO
#
#  samlSSO was inspired by the initial work of Derrick Smith's
#  PhpSaml. This project's intend is to address some structural issues
#  caused by the gradual development of GLPI and the broad amount of
#  wishes expressed by the community.
#
#  Copyright (C) 2024 by Chris Gralike
#  ------------------------------------------------------------------------
#  This script is part of the samlSSO package for GLPI.

# This script requires zip to be installed.
# in debian install it via apt install zip first.

OLDVERSION='1.4.0'
NEWVERSION='1.4.1'
TARGET_VERSION="${1:-$NEWVERSION}"
SEMVER_REGEX='[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9._-]+)?'

# Figure out what the GLPIpath is.
FULLPATH=$(readlink -f "$0")
KNOWN_SUFFIX="/samlsso/tools/mkzip.sh"
GLPIPATH="${FULLPATH%$KNOWN_SUFFIX}"

# Verify GLPIPATH points to an directory.
if [ -d "$GLPIPATH" ]; then
	restore_base_version() {
		if [ "$TARGET_VERSION" != "$NEWVERSION" ]; then
			find "$GLPIPATH/samlsso" -type f -name "*.php" -not -path "*/vendor/*" -exec sed -i -E \
				-e "/@version[[:space:]]+/s/${SEMVER_REGEX}/${NEWVERSION}/" \
				-e "/define\('PLUGIN_SAMLSSO_VERSION'/s/'${SEMVER_REGEX}'/'${NEWVERSION}'/" {} +
		fi
	}
	trap restore_base_version EXIT

	find "$GLPIPATH/samlsso" -type f -name "*.php" -not -path "*/vendor/*" -exec sed -i -E \
		-e "/@version[[:space:]]+/s/${SEMVER_REGEX}/${TARGET_VERSION}/" \
		-e "/define\('PLUGIN_SAMLSSO_VERSION'/s/'${SEMVER_REGEX}'/'${TARGET_VERSION}'/" {} +

	# Run automated tests and verify success before release
	echo "Running automated test suite..."
	php "$GLPIPATH/samlsso/tests/RunAllTests.php"
	TEST_RESULT=$?
	if [ $TEST_RESULT -ne 0 ]; then
		echo "❌ Automated test suite failed! Release package will not be created."
		exit $TEST_RESULT
	fi
	echo "✅ Automated test suite passed successfully."

	# Remove old zipfiles
	if [ -f "$GLPIPATH/samlsso/release/samlsso.zip" ]; then
		rm -f $GLPIPATH/samlsso/release/samlsso.zip
	fi
	if [ -f "$GLPIPATH/samlsso/release/release.zip" ]; then
		rm -f $GLPIPATH/samlsso/release/release.zip
	fi
	
	cd $GLPIPATH;
	if [ -d './samlsso' ]; then
		zip -r ./samlsso/release/samlsso.zip ./samlsso -x "*/tools/*" "*/docs/*" "*/templates/images/*" "*/locales/*.po" "*/locales/*.pot" "*/locales/*.po~" "*/locales/*.mo~" "*/tests/*" "*/samlsso.xml" "*/.vscode/*" "*/.gitignore" "*/.github/*" "*/.git/*" "*/release/*" "*/composer.lock" "*/vendor/bin/*" "*/vendor/myclabs/*" "*/vendor/nikic/*" "*/vendor/phar-io/*" "*/vendor/phpunit/*" "*/vendor/sebastian/*" "*/vendor/theseer/*" "*superpowers*"
	else
		echo "/samlsso not found at $(pwd)";
	fi
else
	echo "Directory $GLPIPATH doesnt exist!";
fi
