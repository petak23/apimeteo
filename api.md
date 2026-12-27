# Meteostanica API – prehľad volaní

Verzia API: `2026-12-10` (`BasePresenter::$api_version`).
Produkčná adresa: `https://apimeteo.echo-msz.eu/`. Všetky cesty nižšie sú relatívne k nej.

Obsah: [Spoločné pravidlá](#spoločné-pravidlá) · [Prehľad](#prehľad-volaní) · [Užívatelia](#užívatelia) · [Zariadenia](#zariadenia) · [Senzory](#senzory) · [Jednotky](#jednotky) · [Pohľady](#pohľady-definície-grafov) · [Grafy](#grafy) · [Verejné JSON](#verejné-json-s-tokenom) · [Komunikácia so zariadeniami](#komunikácia-so-zariadeniami-firmvér) · [Ostatné](#ostatné-a-interné-volania) · [Známe problémy](#známe-problémy)

## Spoločné pravidlá

### Prihlásenie a roly

- Prihlásenie drží **session cookie** (Nette, platnosť 30 dní). Z prehliadača treba posielať `credentials: 'include'`. Hlavička `Authorization` sa na prihlásenie nepoužíva.
- Roly (každá dedí od predchádzajúcej): `guest` → `register` → `active` → `admin`.
- Oprávnenia (ACL) sú v databáze. Stĺpec „Prístup“ vychádza zo snímky `sql/d264787_iot.sql.gz`, produkčná databáza sa môže líšiť.

### CORS

- Povolený origin: `https://vuemeteo.echo-msz.eu`, pri behu na localhoste `http://localhost:5173`.
- Metódy `GET, POST, OPTIONS`, hlavičky `Content-Type, Authorization`, credentials povolené.
- `OPTIONS` vracia `204`.

### Požiadavky a odpovede

- Server HTTP metódu nekontroluje. Uvedená metóda je odporúčaná.
- Vstupné dáta sa posielajú ako JSON v tele požiadavky (výnimka: nahratie OTA súboru).
- **Chyby väčšinou prichádzajú s HTTP 200** a stavom v poli `status` v tele. Skutočný HTTP kód nastavujú `comm/login`, `comm/datajson` a `comm/update`.
- Pri úspechu niektoré volania `status` neposielajú (zoznam užívateľov, merania, nastavenia).

Zamietnutie cez ACL (platí pre všetky volania):

```json
{ "status": 401, "reason": "not_logged_in", "message": "..." }
{ "status": 403, "reason": "no_permission", "message": "..." }
```

**Cudzí objekt:** pri pokuse o prístup k cudziemu zariadeniu alebo senzoru sa pokus zaloguje, užívateľ je **odhlásený** a vráti sa `status: 500`.

### Dátum a čas

Časová zóna je `Europe/Prague`. Formát závisí od volania:

| Kde | Formát |
|---|---|
| Firmvér, údaje zariadení a senzorov, zoznam užívateľov, OTA | `d.m.Y H:i:s` |
| Surové záznamy z DB (`sensor/{id}`, `sensor/last/{id}`, `sensors/measures/{id}`, pole `sensor` v štatistike a grafe) | ISO 8601, napr. `2026-01-02T03:04:05+01:00` |
| Parameter `dateFrom` pri grafoch | `Y-m-d` |
| `sumdata` | `rec_date`: `d.m.Y`, `min_time`/`max_time`: `HH:MM` |

Výnimky v údajoch zariadení a senzorov, ktoré prichádzajú v ISO 8601: `last_bad_login`, `warn_max_fired`, `warn_min_fired` a celý objekt `device` po vytvorení zariadenia.

## Prehľad volaní

„vlastník“ = prihlásený užívateľ, ktorému objekt patrí.

| Metóda | Cesta | Presenter:akcia | Prístup |
|---|---|---|---|
| POST | `login` | `Users:logIn` | všetci |
| GET | `logout` | `Users:logOut` | všetci |
| GET | `user`, `user/user/{id}` | `Users:user` | prihlásený; cudzie `id` len admin |
| GET | `users` | `Users:default` | **len admin** |
| POST | `user/save/{id}` | `Users:save` | `active`+ vlastný profil, admin všetky |
| POST | `user/passwordchange/{id}` | `Users:passwordChange` | `active`+ vlastné heslo, admin všetky |
| GET | `devices` | `Devices:default` | `active`+ (vlastné) |
| GET | `device/{id}` | `Devices:device` | `active`+, vlastník |
| GET | `devices/deviceone` | `Devices:deviceone` | verejné |
| POST | `devices/edit/{id}` | `Devices:edit` | `active`+, vlastník |
| POST | `devices/update/{id}` | `Devices:update` | `active`+, vlastník |
| GET | `sensors/{deviceId}` | `Sensors:sensors` | vlastník |
| GET | `sensor/{id}` | `Sensors:sensor` | vlastník |
| GET | `sensors/measures/{id}` | `Sensors:measures` | vlastník |
| GET | `sensor/last/{id}` | `Sensors:measureslast` | vlastník; senzory zariadenia 1 verejne |
| GET | `sensorstat/{id}` | `Sensors:sensorstat` | vlastník |
| POST | `sensor/edit/{id}` | `Sensors:sensoredit` | vlastník |
| POST | `sensor/delete/{id}` | `Sensors:sensordelete` | vlastník |
| POST | `sensors/edit/{deviceId}` | `Sensors:edit` → `Devices:edit` | ako `devices/edit` |
| GET | `units`, `units/default/1` | `Units:default` | verejné |
| POST | `units/save/{id}` | `Units:save` | admin |
| POST | `units/delete/{id}` | `Units:delete` | admin |
| GET | `views` | `View:views` | `active`+ |
| POST | `views/edit/{id}` | `View:edit` | `active`+, vlastník |
| GET | `chart/sensor/{id}` | `Chart:sensor` | vlastník |
| GET | `chart/sensorchart/{id}` | `Chart:sensorchart` | vlastník (PNG) |
| GET | `chart/{typ}/{viewId}` | `Chart:*` | token pohľadu (PNG) |
| GET | `chart/view/{viewId}` | `Chart:view` | token pohľadu (nefunkčné) |
| GET | `json` | `Json:default` | verejné |
| GET | `json/data/{id}/{token}` | `Json:data` | `json_token` |
| GET | `json/meteo/{id}/{token}` | `Json:meteo` | `json_token` |
| GET | `json/shmu` | `Json:shmu` | verejné |
| POST | `comm` | `Comm:default` | verejné (test) |
| POST | `comm/login` | `Comm:login` | podpis zariadenia |
| POST | `comm/datajson` | `Comm:datajson` | session zariadenia |
| GET | `comm/update/{updateId}` | `Comm:update` | session zariadenia |
| GET | `homepage/myappsettings` | `Homepage:myAppSettings` | verejné |
| GET | `/` | `Homepage:default` | prihlásený (HTML); hosť dostane 500 |
| GET | `monitor/show/{token}/{userId}/` | `Monitor:show` | `monitoring_token` (HTML) |
| GET | `gallery/show/{deviceId}`, `gallery/blob/{deviceId}` | `Gallery:*` | `blob_token` (nefunkčné) |
| GET | `cron`, `crontask/export` | `Crontask:*` | povolené IP (HTML) |

Funkčné sú aj alternatívne tvary: `devices/device/{id}`, `device/{id}/{akcia}`, `unit/save/{id}`, `unit/delete/{id}`, `users/save/{id}`.

---

## Užívatelia

### `POST login`

```json
{ "email": "user@example.com", "password": "..." }
```

Heslo musí mať aspoň 6 znakov. Pri úspechu vracia rovnakú odpoveď ako `GET user` a nastaví cookie.

| `status` | Význam |
|---|---|
| 403 | Registrácia nie je dokončená |
| 500 | Chybný tvar emailu, krátke heslo alebo nesprávne prihlasovacie údaje (aj zablokovaný účet) |

Po zlom hesle sa účet dočasne blokuje: 2ⁿ sekúnd, najviac 900 s.

### `GET logout`

Odpoveď: `{ "status": 200, "message": "...", "user": null, "token": null, "permission": null }`

### `GET user` · `GET user/user/{id}`

Bez `id` vracia prihláseného užívateľa. Iné `id` platí len pre admina, ostatným sa vráti ich vlastný profil.

```json
{
  "status": 200,
  "message": "",
  "user": { "id": 0, "username": "", "email": "", "prefix": "", "id_user_roles": 0, "monitoring_token": "", "monitoringUrl": "" },
  "token": "...",
  "permission": []
}
```

`user` obsahuje aj ďalšie stĺpce účtu: `id_lang`, `id_user_state`, retencie, údaje o posledných prihláseniach a chybách. Hash hesla sa nevracia.

Chyby: `401` neprihlásený, `404` užívateľ neexistuje.

### `GET users`

Len pre admina, ostatní dostanú `403` (`no_permission`). Pole objektov kľúčované `id` užívateľa, bez obalu `status`. Bez hashu hesla, resetovacích a registračných kódov a `comm_id`.

### `POST user/save/{id}`

| Pole | Povinné | Kto smie meniť |
|---|---|---|
| `email` | áno | každý (vlastný profil) |
| `monitoring_token`, `id_lang` | nie | každý (vlastný profil) |
| `username`, `prefix`, `id_user_roles`, `id_user_state` | nie | admin |
| `measures_retention`, `sumdata_retention`, `blob_retention` | nie | admin |

Nepovolené polia sa ignorujú, chýbajúce sa nemenia. Odpoveď je rovnaká ako pri `GET user`.

Chyby: `401`, `403` cudzí profil, `404`, `500` chybný email, `400` chybné dáta.

### `POST user/passwordchange/{id}`

```json
{ "old_password": "...", "new_password": "..." }
```

`old_password` je heslo užívateľa `{id}`, vyžaduje sa aj od admina. Odpoveď `{ "status": 200, "message": "Heslo bolo zmenené.", ... }`.

Nové heslo musí mať aspoň 6 znakov.

Chyby: `401`, `403`, `400` chýbajúce dáta alebo krátke nové heslo, `500` nesprávne staré heslo.

---

## Zariadenia

### `GET devices`

```json
{ "status": 200, "message": "", "data": { "5": { "id": 5, "name": "<prefix>:<meno>", "sensors": [] } } }
```

`data` je kľúčované `id` zariadenia, bez zariadení je `null`.

Zariadenie obsahuje stĺpce tabuľky `devices` (`id`, `name`, `desc`, `user_id`, `monitoring`, `app_name`, `uptime`, `rssi`, `config_ver`, `config_data`, `first_login`, `last_login`, `last_bad_login`, `last_ip`) a navyše `uptime_readable`, `problem_mark`, `sensors`. `passphrase`, `json_token` a `blob_token` sa nevracajú.

Každý senzor obsahuje stĺpce tabuľky `sensors` a navyše `value_unit`, `sensor_class`, `sumdata` (posledných 24 hodinových záznamov), `sumdata_day` (posledný denný súhrn alebo `null`), `minmax_today` (dnešné minimum a maximum `{ min_val, min_time, max_val, max_time }` alebo `null`, ak dnes nie sú merania).

### `GET device/{id}`

Detail ako vyššie, navyše:

| Pole | Popis |
|---|---|
| `passphrase` | **dešifrovaná**, len pre vlastníka |
| `json_token`, `blob_token` | tokeny zariadenia, len pre vlastníka |
| `name_no_prefix` | názov bez prefixu |
| `jsonUrl`, `jsonUrl2` | odkazy na verejné JSON |
| `blobUrl` | odkaz na galériu alebo `null` |
| `url` | adresa pre zariadenie |
| `last_data_time` | posledná aktivita |
| `updates` | pole OTA (`id`, `fromVersion`, `fileHash`, `filename`, `inserted`, `downloaded`) alebo `null` |

Chyby: `404` neexistuje, `500` cudzie zariadenie alebo chybná passphrase.

### `GET devices/deviceone`

Verejné údaje zariadenia s `id = 1`.

```json
{
  "status": 200,
  "message": "",
  "data": {
    "1": {
      "id": 1,
      "name": "...",
      "desc": "...",
      "sensors": {
        "<sensorId>": {
          "value_unit": "", "name": "", "desc": "", "last_data_time": "", "last_out_value": 0,
          "sumdata": [], "sumdata_day": null, "minmax_today": null
        }
      }
    }
  }
}
```

### `POST devices/edit/{id}`

`id = 0` vytvorí zariadenie.

| Pole | Povinné | Poznámka |
|---|---|---|
| `name` | áno | bez prefixu, ten doplní server |
| `passphrase` | pri vytvorení | pri úprave prázdna = nemeniť |
| `desc`, `monitoring`, `json_token`, `blob_token`, `config_ver`, `config_data` | nie | chýbajúce sa nemenia |

Odpoveď `{ "status": 200, "message": "..." }`, pri vytvorení navyše `device` (záznam z DB bez `passphrase`, `json_token` a `blob_token`).

Chyby: `404` chybné dáta alebo neexistuje, `400` chýba passphrase, `500` duplicitný názov alebo cudzie zariadenie.

### `POST devices/update/{id}` (OTA aktualizácie)

**Nahratie** (`multipart/form-data`):

| Pole | Popis |
|---|---|
| `fromVersion` | povinné, najviac 200 znakov |
| `file` | súbor firmvéru |

Odpoveď: `{ "status": 200, "message": "...", "data": { } }`

**Zmazanie** (formulár, alebo JSON s hlavičkou `Content-Type: application/json`; bez nej sa JSON telo neprečíta):

```json
{ "delete": true, "update_id": 12 }
```

Chyby: `404` zariadenie, `400` chybný vstup alebo zmazanie zlyhalo, `500` cudzie zariadenie alebo aktualizácia pre danú verziu už existuje.

---

## Senzory

### `GET sensors/{deviceId}`

Zariadenie so senzormi: `{ "status": 200, "data": { ... } }`, štruktúra ako položka v `GET devices` (bez `passphrase` a tokenov, bez `minmax_today`).
Chyby: `404`, `401`, `500` cudzie.

### `GET sensor/{id}`

```json
{ "status": 200, "message": "OK", "sensor": { "id": 0, "name": "", "dev_name": "", "dev_desc": "", "user_id": 0, "unit": "" } }
```

`sensor` obsahuje všetky stĺpce tabuľky `sensors`. Chyby (`sensor: null`): `404`, `401`, `500` cudzí.

Rovnaké chyby majú aj ostatné senzorové volania, ktoré overujú vlastníka.

### `GET sensors/measures/{id}`

Posledných 50 meraní, najnovšie prvé. Pole bez obalu:

```json
[ { "id": 0, "sensor_id": 0, "data_time": "...", "server_time": "...", "s_value": 0, "session_id": 0, "remote_ip": "", "out_value": 0, "status": 0 } ]
```

### `GET sensor/last/{id}`

Jeden záznam merania (rovnaké polia). Bez merania `{ "status": 404, "message": "..." }`.

### `GET sensorstat/{id}`

| Parameter (query) | Predvolené | Popis |
|---|---|---|
| `dateFrom` | – | `Y-m-d`; bez neho posledné 3 dni |
| `lenDays` | 7 | dĺžka obdobia; bez `dateFrom` sa použije 3 |
| [posun a predvoľby](#parametre-posunu-a-predvolieb) | | |

`altYear` sa prijíma, ale v odpovedi je vždy `null`.

Odpoveď: `status`, `allowCompare`, `id`, `dateFrom`, `lenDays`, `altYear`, `chW`, `chH`, `maxW`, `sensor`, `source1`, `isKompozit`, `isChart`, `measureStats` (`min_time`, `max_time`, `count`), `sumdataStats` (`min_date`, `max_date`, `count`), `sumdataCount`, `devices`, `years`, `items`, `name`, `desc`.

`mesicniSumarizace[rok][mesiac]` len pre niektoré triedy senzora:

- trieda 1: `{ min, max, avg }`
- trieda 3: súčet za mesiac, plus `[rok]["celkem"]`

### `POST sensor/edit/{id}`

Posielajú sa len menené polia:

- `name` (neprázdny; **premenovanie preruší príjem dát**, kým firmvér nepošle nové meno)
- `desc`, `order`, `id_value_types`, `msg_rate`, `display_nodata_interval`, `preprocess_data`, `preprocess_factor`
- `warn_max`, `warn_max_after`, `warn_max_val`, `warn_max_val_off`, `warn_max_text`
- `warn_min`, `warn_min_after`, `warn_min_val`, `warn_min_val_off`, `warn_min_text`

Odpoveď ako `GET sensor/{id}`.
Chyby: `404` chybné dáta alebo neexistuje, `401`, `500`.

### `POST sensor/delete/{id}`

Zmaže senzor, jeho merania, súhrny, notifikácie **a celé grafy (pohľady), ktoré ho obsahujú**.
Odpoveď: `{ "status": 200, "message": "Senzor bol vymazaný." }`

### Triedy senzorov (`id_sensor_classes`)

| ID | Názov | Poznámka |
|---|---|---|
| 1 | `CONTINUOUS_MINMAXAVG` | spojitá hodnota so súhrnmi |
| 2 | `CONTINUOUS` | spojitá hodnota |
| 3 | `IMPULSE_SUM` | príjem dát zatiaľ nie je podporovaný |
| 4 | `RAIN_SUM` | súčet zrážok |

---

## Jednotky

| Volanie | Odpoveď |
|---|---|
| `GET units` | `{ "status": 200, "data": { "<id>": "<unit>" } }` |
| `GET units/default/1` | `{ "status": 200, "data": { "<id>": { "id", "unit", "description" } } }` |

### `POST units/save/{id}`

```json
{ "unit": "°C", "description": "Teplota" }
```

`id = 0` pridá novú jednotku. Odpoveď: `message`, `status`, `data` (úplný zoznam).
Chyby: `401`, `403`, `400` prázdne dáta, `404`, `500`.

### `POST units/delete/{id}`

Odpoveď ako pri uložení. Chyby: `401`, `403`, `500`.

---

## Pohľady (definície grafov)

### `GET views`

```json
{ "status": 200, "data": { "views": {}, "tokens": {}, "tokenView": {}, "sensors": {} } }
```

- `views` – pohľady kľúčované `id`, s položkami `items`
- `tokens` – použité tokeny
- `tokenView` – pohľady zoskupené podľa tokenu
- `sensors` – všetky senzory užívateľa

### `POST views/edit/{id}`

Bez `id` (alebo `0`) vytvorí nový pohľad. Polia: `name`, `vdesc`, `token`, `vorder`, `render`, `allow_compare`, `app_name`.

Odpoveď: `{ "status": 200, "message": "Graf sa uložil." }`
Chyby: `401`, `400` chýbajúce dáta, `403` pohľad neexistuje alebo je cudzí.

Mazanie pohľadov a úprava ich položiek v API nie sú.

---

## Grafy

### Parametre posunu a predvolieb

Platia pre `sensorstat`, `chart/sensor` a `chart/view`. Aktivujú sa ľubovoľnou neprázdnou hodnotou, napr. `?plus=1`.

| Parametre | Účinok |
|---|---|
| `plus`, `minus` | posun o `lenDays` |
| `plusMon`, `minusMon`, `plusYear`, `minusYear` | posun o mesiac alebo rok |
| `altplus`, `altminus` | zmena porovnávacieho roka |
| `currentday`, `current`, `currentweek`, `currentmonth`, `currentyear` | posledný 1 / 3 / 8 / 31 dní, aktuálny rok |

### `GET chart/sensor/{id}`

JSON s podkladmi pre graf. Parametre: `dateFrom`, `lenDays` (7), `altYear`, posun a predvoľby.

Odpoveď: `status`, `allowCompare`, `id`, `dateFrom`, `lenDays`, `altYear`, `chW`, `chH`, `maxW`, `sensor`, `source1`, `isKompozit`, `devices`, `years`, `isChart`, `items`, `name`, `desc`.

### `GET chart/sensorchart/{id}`

PNG graf jedného senzora.

`?dateFrom=2026-01-01&lenDays=7[&altYear=2025]` – `dateFrom` a `lenDays` sú povinné.

### Obrázky pohľadu (PNG)

`GET chart/{typ}/{viewId}?token=<token>&dateFrom=<Y-m-d>&lenDays=<dni>[&altYear=<rok>]`

`token`, `dateFrom` a `lenDays` musia byť v URL. Prázdne `dateFrom` znamená pred 3 dňami, `lenDays=0` znamená 3.

| `{typ}` | Graf |
|---|---|
| `chart` | čiarový |
| `line` | vodorovné čiary (smer vetra) |
| `bar` | stĺpcový (zrážky) |
| `coverage` | pokrytie dát po rokoch |
| `avgtemp` | priemerná teplota |
| `avgyears0` | porovnanie rokov – denný priemer |
| `avgyears1` | porovnanie rokov – denné minimum |

---

## Verejné JSON (s tokenom)

Token je `json_token` zariadenia. Hotové odkazy vracia `GET device/{id}`.

### `GET json`

Popis API: `{ "status": "200", "message": "JSON API", "data": { "baseUrl", "data_link", "meteo_link" } }`

Správny tvar odkazov je `json/data/{id}/{token}`. Odkaz na `json/shmu` sa tu neuvádza.

### `GET json/data/{id}/{token}`

```json
{
  "status": "200",
  "message": "OK",
  "data": { "device_id": 0, "device_name": "", "device_desc": "", "sensors": [] }
}
```

Každý senzor má navyše `status`: `OK`, `too_old_msg` alebo `not_yet_connected`.

### `GET json/meteo/{id}/{token}?temp={meno}&rain={meno}`

`temp` a `rain` sú názvy senzorov teploty a zrážok.

```json
{
  "error_temp": null,
  "error_rain": null,
  "status": "200",
  "message": "OK",
  "a_week":    { "rain": 0, "temp_min": 0, "temp_max": 0 },
  "yesterday": { "rain": 0, "temp_min": 0, "temp_max": 0 },
  "night":     { "rain": 0, "temp_min": 0, "temp_max": 0 },
  "today":     { "rain": 0, "temp_min": 0, "temp_max": 0 },
  "now":       { "temp": 0, "valid": "Y", "timestamp": "d.m.Y H:i:s" },
  "temp_now": 0
}
```

Chyby volaní `json/data` a `json/meteo`: `400` chýba id alebo token, `404` zariadenie, `403` nesprávny token. Pri úspechu je `status` reťazec, pri chybe číslo.

### `GET json/shmu`

Verejné, **bez tokenu**. Dáta stanice SHMÚ Gánovce (open data, licencia CC BY 4.0) za posledných 24 hodín, najnovší záznam prvý. Záznamy ukladá hodinová úloha `cron`.

```json
{
  "status": "200",
  "message": "OK",
  "source": "Zdroj: SHMÚ, licencia CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/deed.sk)",
  "station_id": 11952,
  "station_name": "Gánovce",
  "station_elevation": 700,
  "data": [
    {
      "data_time": "d.m.Y H:i:s",
      "t": 0, "tprz": 0, "vlh_rel": 0, "tlak": 0, "vie_pr_rych": 0,
      "vie_max_rych": 0, "vie_pr_smer": 0, "zra_uhrn": 0, "zglo": 0, "sneh_pokr": 0
    }
  ]
}
```

| Pole | Význam |
|---|---|
| `t`, `tprz` | teplota vzduchu 2 m, teplota pri zemi [°C] |
| `vlh_rel` | relatívna vlhkosť [%] |
| `tlak` | tlak vzduchu [hPa] |
| `vie_pr_rych`, `vie_max_rych` | priemerná a maximálna rýchlosť vetra [m/s] |
| `vie_pr_smer` | priemerný smer vetra [°] |
| `zra_uhrn` | úhrn zrážok [mm] |
| `zglo` | globálne žiarenie |
| `sneh_pokr` | výška snehovej pokrývky [cm] |

Hodnota, ktorú SHMÚ nedodal, je `null`. `station_elevation` je v m n. m. Záznamy staršie ako 365 dní sa mažú.

---

## Komunikácia so zariadeniami (firmvér)

Postup: `comm/login` → `comm/datajson` → (ak príde `ota_update`) `comm/update/{id}`.

`masterPassword` je zdieľané tajomstvo servera a zariadenia. Všetky hashe sú SHA-256 ako hex reťazec malými písmenami.

### `POST comm/login`

```json
{
  "device_name": "<prefix>:<meno>",
  "login_time": "d.m.Y H:i:s",
  "appname": "<názov a verzia aplikácie>",
  "comm_key": "<hash>"
}
```

`comm_key = sha256(device_name + masterPassword + login_time + appname)`

Úspech:

```json
{ "status": 200, "device_id": 0, "session_id": 0, "session_hash": "8 znakov" }
```

Chyba: HTTP `400`, `{ "status": 400, "message": "ERR ..." }`.

Nové prihlásenie zruší predchádzajúcu session zariadenia. Session platí 24 hodín.

### `POST comm/datajson`

```json
{
  "session_id": 0,
  "session_hash": "...",
  "sensors": [
    {
      "id": "te",
      "raw_value": "22.35",
      "id_sensor_classes": 1,
      "id_value_types": 1,
      "preprocess_factor": null,
      "msg_rate": 600
    }
  ],
  "last_measure": "d.m.Y H:i:s",
  "priority": 1,
  "data_length": 0,
  "payload_hash": "<hash>",
  "uptime": "71456128",
  "log": "voliteľná správa"
}
```

Výpočet podpisu:

1. `data_string` = JSON objektu `{"sensors":…,"last_measure":…,"priority":…}` v tomto poradí kľúčov.
2. `data_length` = dĺžka `data_string` v bajtoch.
3. `payload_hash = sha256(data_length + ";" + data_string + masterPassword)`

Server si `data_string` skladá znova cez PHP `json_encode` s predvolenými voľbami, preto musí sedieť presne: bez medzier, `/` ako `\/`, znaky mimo ASCII ako `\uXXXX` (napr. `°` = `°`).

- `sensors[].id` je názov senzora. Neznámy senzor sa vytvorí automaticky.
- `id_sensor_classes`, `id_value_types` a `preprocess_factor` sú potrebné pri vytvorení nového senzora. `msg_rate` je voliteľné (predvolene 3600).

Úspech: `{ "status": 200, "message": "OK" }`, prípadne aj `"ota_update": <updateId>`.

Chyba: HTTP `400` (vypršaná session `401`), `{ "status": ..., "message": "..." }`.

### `GET comm/update/{updateId}`

Hlavička požiadavky: `x-ra-1: <session_id>:<session_hash>`

Úspech: binárny súbor `update.bin`, hlavička odpovede `x-ra-1` = SHA-256 súboru. Aktualizácia sa tým označí ako stiahnutá.

Chyby (`text/plain`, `ERR ...`): `403` session alebo cudzia či neexistujúca aktualizácia, `400` chýbajúci súbor a iné.

### `POST comm`

Testovacie volanie, vráti prijaté dáta: `{ "status": 200, "message": "Testovacia akcia.", "data": ... }`

---

## Ostatné a interné volania

### `GET homepage/myappsettings`

Konfigurácia bez obalu `status`: `links`, `appName`, `dataRetentionDays`, `minYear`, `basePath`. `masterPassword` sa nevracia.

### Stránky a úlohy (HTML, nie JSON)

| Cesta | Popis |
|---|---|
| `/` | úvodná stránka API |
| `monitor/show/{token}/{userId}/` | prehľad zariadení užívateľa, token je `monitoring_token` |
| `cron` | hodinová úloha (limity, notifikácie, súhrny, sťahovanie dát SHMÚ pre `json/shmu`), o 00. hodine aj čistenie dát |
| `crontask/export` | export meraní; vyžaduje registrovanú službu `ExportPlugin` |

`cron` a `crontask/export` fungujú len z povolených IP adries.

---

## Známe problémy

Zistené čítaním kódu pri tvorbe dokumentu. Volania neboli spúšťané proti serveru; smerovanie a pravidlá ACL boli overené lokálne.

**Funkčnosť**

1. `gallery/*`: v ACL chýba zdroj `Gallery`, volanie skončí výnimkou (HTTP 500). Chýbajú aj šablóny galérie.
2. `chart/view/{viewId}`: chýba šablóna `Chart/view.latte`.