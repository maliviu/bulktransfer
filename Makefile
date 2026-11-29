# SPDX-FileCopyrightText: 2026 maliviu
# SPDX-License-Identifier: AGPL-3.0-or-later

app_name := bulktransfer
build_dir := $(CURDIR)/build
artifacts := $(build_dir)/artifacts
stage := $(artifacts)/$(app_name)
# What a server needs; everything else (src/, tests/, node_modules/, vendor/, tooling) stays out.
release_files := appinfo lib templates img js l10n docs LICENSES README.md CHANGELOG.md
cert_dir ?= $(HOME)/.nextcloud/certificates

.PHONY: all build appstore sign test lint clean

all: build

build:
	npm ci
	npm run build

## Release archive: build/artifacts/bulktransfer.tar.gz with one top-level bulktransfer/ folder.
appstore: build
	rm -rf $(stage) $(artifacts)/$(app_name).tar.gz
	mkdir -p $(stage)
	for f in $(release_files); do if [ -e "$$f" ]; then cp -R "$$f" $(stage)/; fi; done
	tar -czf $(artifacts)/$(app_name).tar.gz -C $(artifacts) $(app_name)
	@echo "Built $(artifacts)/$(app_name).tar.gz"

## Signature for the App Store upload form (needs $(cert_dir)/$(app_name).key).
sign:
	openssl dgst -sha512 -sign $(cert_dir)/$(app_name).key $(artifacts)/$(app_name).tar.gz | openssl base64 -A
	@echo

test:
	composer test:unit

lint:
	composer lint
	composer cs:check
	composer psalm

clean:
	rm -rf $(build_dir) js
