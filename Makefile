# Local settings, not committed: e.g. DEPLOY_DEST = host:/path/to/wp-content/plugins/archive-for-reddit/
-include Makefile.local

PLAYGROUND := npx --yes @wp-playground/cli@3.1.57
PLUGIN_CHECK_VERSION := 2.2.0
# Dotfiles (.git, .github in dependencies…), tests and build files stay behind: Plugin Check rejects hidden files.
RSYNC      := rsync -av --delete --exclude '.*' --exclude tests --exclude docs --exclude Makefile --exclude Makefile.local --exclude dist

# Judges a Playground run by its out dir ($(1)) and the exit status in $$status: prints result.txt and
# fails if the run failed, wrote no results ($(2) didn't finish) or has a FAIL line.
playground_result = { if test -s "$(1)/result.txt"; then cat "$(1)/result.txt"; else echo "No results: $(2) didn't finish"; false; fi && ! grep -q '^FAIL' "$(1)/result.txt" && { test $$status -eq 0 || { echo "Playground exited with $$status"; false; }; }; }

.PHONY: help test smoke smoke-min demo check plugin-check deploy deploy-dry deploy-dest dist

help: ## List targets
	@grep -hE '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-13s %s\n", $$1, $$2}'

test: ## Standalone unit tests (no WordPress)
	@for t in tests/*Test.php; do test -e "$$t" || continue; php "$$t" || exit 1; done

smoke: vendor/autoload.php ## End-to-end checks in WordPress Playground (needs Node and npx)
	@out=$$(mktemp -d) && trap 'rm -rf "$$out"' EXIT && \
	$(PLAYGROUND) run-blueprint --quiet \
		--blueprint=tests/playground/blueprint.json \
		--mount=$(CURDIR):/wordpress/wp-content/plugins/archive-for-reddit \
		--mount=$(CURDIR)/tests/playground:/smoke \
		--mount="$$out":/out; \
	status=$$?; \
	$(call playground_result,$$out,the smoke script)

# The CLI's --php flag is ignored by run-blueprint, so the oldest supported PHP comes from a copy of the blueprint.
smoke-min: vendor/autoload.php ## Smoke on the oldest supported PHP (8.1)
	@out=$$(mktemp -d) && trap 'rm -rf "$$out"' EXIT && \
	php -r '$$b = json_decode( file_get_contents( "tests/playground/blueprint.json" ), true ); $$b["preferredVersions"] = [ "php" => "8.1", "wp" => "latest" ]; echo json_encode( $$b );' > "$$out/blueprint.json" && \
	$(PLAYGROUND) run-blueprint --quiet \
		--blueprint="$$out/blueprint.json" \
		--mount=$(CURDIR):/wordpress/wp-content/plugins/archive-for-reddit \
		--mount=$(CURDIR)/tests/playground:/smoke \
		--mount="$$out":/out; \
	status=$$?; \
	$(call playground_result,$$out,the smoke script)

demo: vendor/autoload.php ## Serve a throwaway site with ~60 demo items, logged in (Ctrl-C stops)
	$(PLAYGROUND) server --blueprint=tests/demo/blueprint.json \
		--mount=$(CURDIR):/wordpress/wp-content/plugins/archive-for-reddit \
		--mount=$(CURDIR)/tests/demo:/demo

check: test smoke ## Unit tests, then smoke

plugin-check: ## Plugin Check's PHPCS sniffs over the shipped files (downloads Plugin Check once)
	@tests/plugin-check.sh $(PLUGIN_CHECK_VERSION)

deploy: deploy-dest ## Copy the working tree to DEPLOY_DEST (runtime deps only)
	composer install --no-dev
	$(RSYNC) ./ $(DEPLOY_DEST)

deploy-dry: deploy-dest ## Show what deploy would copy and delete
	$(RSYNC) --dry-run ./ $(DEPLOY_DEST)

deploy-dest:
	@test -n "$(DEPLOY_DEST)" || { echo "Set DEPLOY_DEST in Makefile.local or on the command line (make deploy DEPLOY_DEST=host:/path/)"; exit 1; }

# Built from the last commit, not the working tree, so untracked and uncommitted files stay out of a release.
dist: ## Build dist/archive-for-reddit.zip from HEAD (runtime deps only)
	rm -rf dist && mkdir -p dist/archive-for-reddit
	git archive HEAD | tar -x -C dist/archive-for-reddit
	composer install --no-dev --no-interaction --quiet --working-dir=dist/archive-for-reddit
	find dist/archive-for-reddit -mindepth 1 -name '.*' -prune -exec rm -rf {} +
	# composer.json stays: wp-app's settings page finds the plugin by it.
	cd dist/archive-for-reddit && rm -rf tests docs Makefile && rm -f composer.lock README.md vendor/akirk/wp-app/AGENTS.md vendor/akirk/wp-app/README.md vendor/akirk/wp-app/composer.json
	cd dist && zip -qr archive-for-reddit.zip archive-for-reddit && rm -rf archive-for-reddit
	@ls dist/*

vendor/autoload.php:
	composer install --no-dev
