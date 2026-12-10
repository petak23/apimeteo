# Apimeteo: Serverová časť aplikácie pre meteostanicu

Pôvodný repozitár na github-e: https://github.com/petrbrouzda/RatatoskrIoT

## Odkazy na pôvodné články:

Informace, motivace a použití jsou popsány zde: https://pebrou.wordpress.com/2021/01/07/kostra-hotove-iot-aplikace-pro-esp32-esp8266-a-k-tomu-nejaky-server-1-n/

Návod k instalaci serveru najdete zde: https://pebrou.wordpress.com/2021/01/18/kostra-hotove-iot-aplikace-pro-esp32-esp8266-a-k-tomu-nejaky-server-4-4/

Pokud chcete replikovat data do jiného systému: https://pebrou.wordpress.com/2021/01/19/ratatoskriot-replikace-dat-do-jineho-systemu/

---

## Deployment

- `php ../ftp-deployment/deployment deployment.ini`

## github personal token:

- pregeneruj token na: (https://github.com/settings/tokens)
- použi príkaz: `git remote set-url origin https://petak23:!!!TOKEN!!!@github.com/petak23/apimeteo.git`

## Nette Tester

- `vendor/bin/tester .`