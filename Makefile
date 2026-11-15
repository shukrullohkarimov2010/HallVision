# Thin wrapper: on Windows (no GNU make) use `.\make.ps1 <target>` directly. Same targets.
# Local, Docker-free workflow: see README.md and docs/DECISIONS.md.
PS = powershell -NoProfile -ExecutionPolicy Bypass -File make.ps1
.PHONY: init up down ps migrate seed-demo test test-backend test-ai test-edge test-web test-e2e lint sim
init up down ps migrate seed-demo test test-backend test-ai test-edge test-web test-e2e lint sim:
	$(PS) $@
