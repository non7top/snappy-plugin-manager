export DOCKER_UID := $(shell id -u)
export DOCKER_GID := $(shell id -g)

.PHONY: vendor test lint

vendor:
	docker compose run --rm composer install --no-dev --no-interaction --optimize-autoloader; rc=$$?; docker compose down; exit $$rc

test: vendor
	bash test/run.sh

lint:
	docker compose run --rm lint; rc=$$?; docker compose down; exit $$rc
