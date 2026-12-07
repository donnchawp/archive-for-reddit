#!/bin/sh
# Runs the PHPCS sniffs of Plugin Check (the wordpress.org plugin) over the files a release ships, and fails on any
# finding. Only .php files are read, so of what make dist leaves out only folders with PHP need ignoring.
# Plugin Check's other checks (readme, file types...) aren't covered: run the plugin itself for those.
# Usage: tests/plugin-check.sh <plugin-check version>
set -eu
version=$1
cd "$(dirname "$0")/.."
cache=.cache/plugin-check-$version
pc=$cache/plugin-check
if [ ! -f "$pc/vendor/bin/phpcs" ]; then
	rm -rf "$cache" && mkdir -p "$cache"
	curl -sSfL -o "$cache/plugin-check.zip" "https://downloads.wordpress.org/plugin/plugin-check.$version.zip"
	unzip -q "$cache/plugin-check.zip" -d "$cache"
fi
pc=$(cd "$pc" && pwd)

# The checks Plugin Check runs through PHPCS, each with the sniffs it names (includes/Checker/Checks), and the
# prefixes and text domain it would find for this plugin.
sniffs=WordPress.Security.EscapeOutput,PluginCheck.Security.VerifyNonce,WordPress.Security.SafeRedirect,PluginCheck.Security.DirectDB,WordPress.WP.I18n,WordPress.DB.DirectDatabaseQuery,PluginCheck.CodeAnalysis.EnqueuedResourceOffloading,PluginCheck.CodeAnalysis.Offloading,PluginCheck.CodeAnalysis.WriteFile,PluginCheck.CodeAnalysis.PHPErrorReporting,PluginCheck.CodeAnalysis.Localhost,WordPress.NamingConventions.PrefixAllGlobals,PluginCheck.CodeAnalysis.SettingSanitization,WordPress.WP.EnqueuedResourceParameters,WordPress.WP.EnqueuedResources,WordPress.DB.SlowDBQuery,WordPressVIPMinimum.Performance.WPQueryParams
# Mirrors what make dist drops: hidden paths (.cache included), tests and docs. vendor and dist aren't ours to check.
ignore='*/\.*,*/tests/*,*/docs/*,*/vendor/*,*/dist/*'
status=0
php "$pc/vendor/bin/phpcs" -q --extensions=php --standard=WordPress,PluginCheck,WordPressVIPMinimum --sniffs="$sniffs" \
	--runtime-set prefixes archive_for_reddit,ArchiveForReddit --runtime-set text_domain archive-for-reddit --ignore="$ignore" . || status=1
php "$pc/vendor/bin/phpcs" -q --extensions=php --standard="$pc/phpcs-rulesets/plugin-review.xml" --ignore="$ignore" . || status=1
[ $status -eq 0 ] && echo "Plugin Check $version sniffs: no findings"
exit $status
