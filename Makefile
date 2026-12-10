# Build a release tarball for the Nextcloud app store:  make appstore
app_name = townsquare
build_dir = build/$(app_name)

.PHONY: build appstore clean

build:
	npm ci
	npm run build

appstore: clean build
	mkdir -p $(build_dir)
	tar --exclude-from=.nextcloudignore -cf - . | tar -xf - -C $(build_dir)
	tar -czf build/$(app_name).tar.gz -C build $(app_name)
	@echo "Release archive: build/$(app_name).tar.gz"

clean:
	rm -rf build
