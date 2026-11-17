# Thin wrapper: on Windows (no GNU make) use `.\make.ps1 <target>` directly. Same targets.
# Local, Docker-free workflow: see README.md and docs/DECISIONS.md.
PS = powershell -NoProfile -ExecutionPolicy Bypass -File make.ps1
.PHONY: init up down ps migrate seed-demo test test-backend test-ai test-edge test-web test-e2e lint sim sim-video
init up down ps migrate seed-demo test test-backend test-ai test-edge test-web test-e2e lint sim sim-video:
	$(PS) $@

# Production stack on Docker (docs/RUNBOOK.md); needs .env.prod
DCP = docker compose -f docker-compose.prod.yml --env-file .env.prod
.PHONY: prod-build prod-migrate prod-up prod-down
prod-build:
	$(DCP) build
prod-migrate:
	$(DCP) run --rm migrate
prod-up:
	$(DCP) up -d
prod-down:
	$(DCP) down
