#!/bin/sh
# Runs the PHPCS sniffs of Plugin Check (the wordpress.org plugin) over the files a release ships, and fails on any
# finding. Plugin Check's other checks (readme, file types...) aren't covered: run the plugin itself for those.
# Usage: tests/plugin-check.sh <plugin-check version>
set -eu
version=$1
cache=.cache/plugin-check-$version
pc=$cache/plugin-check
if [ ! -f "$pc/vendor/bin/phpcs" ]; then
	rm -rf "$cache" && mkdir -p "$cache"
	curl -sSfL -o "$cache/plugin-check.zip" "https://downloads.wordpress.org/plugin/plugin-check.$version.zip"
	unzip -q "$cache/plugin-check.zip" -d "$cache"
fi
pc=$(cd "$pc" && pwd)

stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
# What make dist ships, from the working tree: tracked and new files, less tests, docs and build files.
git ls-files -co --exclude-standard | grep -vE '^(tests|docs|dist|vendor)/|^(Makefile|README\.md|composer\.lock)$|^\.|/\.' \
	| rsync -a --files-from=- ./ "$stage/archive-for-reddit/"
cd "$stage/archive-for-reddit"

# The checks Plugin Check runs through PHPCS, each with the sniffs it names (includes/Checker/Checks), and the
# prefixes and text domain it would find for this plugin.
sniffs=WordPress.Security.EscapeOutput,PluginCheck.Security.VerifyNonce,WordPress.Security.SafeRedirect,PluginCheck.Security.DirectDB,WordPress.WP.I18n,WordPress.DB.DirectDatabaseQuery,PluginCheck.CodeAnalysis.EnqueuedResourceOffloading,PluginCheck.CodeAnalysis.Offloading,PluginCheck.CodeAnalysis.WriteFile,PluginCheck.CodeAnalysis.PHPErrorReporting,PluginCheck.CodeAnalysis.Localhost,WordPress.NamingConventions.PrefixAllGlobals,PluginCheck.CodeAnalysis.SettingSanitization,WordPress.WP.EnqueuedResourceParameters,WordPress.WP.EnqueuedResources,WordPress.DB.SlowDBQuery,WordPressVIPMinimum.Performance.WPQueryParams
status=0
php "$pc/vendor/bin/phpcs" -q --extensions=php --standard=WordPress,PluginCheck,WordPressVIPMinimum --sniffs="$sniffs" \
	--runtime-set prefixes archive_for_reddit,ArchiveForReddit --runtime-set text_domain archive-for-reddit . || status=1
php "$pc/vendor/bin/phpcs" -q --extensions=php --standard="$pc/phpcs-rulesets/plugin-review.xml" . || status=1
[ $status -eq 0 ] && echo "Plugin Check $version sniffs: no findings"
exit $status
