# HallVision

Мультиарендный SaaS видеоаналитики залов ресторанов. Подробности — `CLAUDE.md` и `docs/`.

## Локальный запуск (Windows, без Docker)
```powershell
.\make.ps1 init     # .env, секреты, БД MySQL, redis/mailpit/S3, бакет
.\make.ps1 up       # запуск сервисов (redis, mailpit, s3, backend, queue, scheduler, reverb, ai, web)
.\make.ps1 ps       # статус
.\make.ps1 test     # все тесты
```
Инструменты лежат в `D:\hallvision-tools` (переменная `HV_TOOLS`), см. `infra/local/env.ps1`.
