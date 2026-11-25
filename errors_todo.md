# Zistené chyby v `app/` – TODO

Kontrola: 21.11.2026 (`php -l`, `latte-lint`, PHPStan level 5 + ručné overenie v kóde a DB schéme).
Syntaktické chyby PHP ani Latte šablón neboli nájdené.

Stav: všetky body okrem `processImages()` sú opravené (zatiaľ necommitnuté). Každá oprava prešla `php -l` a PHPStan bez nových chýb; DI kontajner sa skompiluje. **Proti DB a so zariadeniami netestované** – pozri sekciu „Treba overiť“ na konci.

## 🔴 Kritické – bezpečnosť

- [x] **1. Obídenie prihlásenia zariadenia** – `app/Presenters/CommPresenter.php:107`
  Pri zlom `comm_key` sa klientovi v JSON vráti správny hash (`Expected: {$control_hash}`). Útočník pošle ľubovoľný hash, dostane správny a pri druhom pokuse sa prihlási.
  Rovnako `app/Presenters/CommPresenter.php:213` vracia správny `payload_hash`.
  **Oprava:** `actionLogin` aj `actionDatajson` vracajú len `Not valid sha256 of message!` bez očakávaného hashu; porovnanie cez `hash_equals()`; chýbajúce `comm_key`/`login_time`/`appname`/`payload_hash` sa berú ako zlý podpis. Do logu sa namiesto `str_message` (obsahoval **masterPassword**) píše len `data_string`. `app_name` zariadenia sa aktualizuje až po overení podpisu (predtým ho mohol prepísať ktokoľvek).
- [x] **2. Sťahovanie OTA aktualizácií bez autentizácie** – `app/Presenters/CommPresenter.php:279-292`
  Kontrola session je zakomentovaná, overuje sa len existencia hlavičky `x-ra-1`, nie jej hodnota.
  **Oprava:** `actionUpdate` vyžaduje `x-ra-1: <session_id>:<session_hash>` (hodnoty z `comm/login`), session overí `PV_Sessions::checkSessionPV()` a aktualizácia musí patriť zariadeniu tejto session. Overuje sa pred hľadaním aktualizácie; neexistujúca aj cudzia aktualizácia vrátia rovnakú odpoveď 403. `checkSessionPV()` / `checkSession()` porovnávajú hash cez `hash_equals()`.
- [x] **3. Cudzie zariadenie aj s dešifrovanou passphrase** – `app/Presenters/DevicesPresenter.php:55`
  `actionDevice` nekontroluje, či zariadenie patrí prihlásenému užívateľovi.
  **Oprava:** nová metóda `BasePresenter::requireOwner()` (neprihlásený → 401; cudzí → audit log, odhlásenie, 500 – rovnako ako `getAndCheckSensorAccess()`). `actionDevice` ju volá pred dešifrovaním passphrase.
- [x] **4. Cudzie senzory a merania bez kontroly vlastníka**
  - `app/Presenters/SensorsPresenter.php:44` – `actionSensors`
  - `app/Presenters/SensorsPresenter.php:57-65` – `actionMeasures`, `actionMeasureslast`
  **Oprava:** `actionSensors` → `requireOwner()`; `actionMeasures` → `getAndCheckSensorAccess()`; `actionMeasureslast` → to isté, okrem senzorov verejného zariadenia `PV_Devices::PUBLIC_DEVICE_ID` (= 1, to isté, ktoré verejne ukazuje `Devices:deviceone`; ACL v DB povoľuje hosťovi `measureslast`).
- [x] **5. Úprava cudzieho účtu / vlastnej roly** – `app/Presenters/UsersPresenter.php:113`
  `actionSave($id)` nekontroluje `$id` a do DB zapíše celý POST (možno meniť `id_user_roles`, `phash`…). Overené: rola `active` (3) má v DB `save` povolené.
  **Oprava:** kontrola prihlásenia, `$id` (bežný užívateľ len sám seba, admin = rola > 3 kohokoľvek), existencie užívateľa a JSON. Do DB idú len polia zo zoznamu: `SAVE_FIELDS_USER` (`email`, `monitoring_token`, `id_lang`) a pre admina aj `SAVE_FIELDS_ADMIN` (`username`, `prefix`, `id_user_roles`, `id_user_state`, `*_retention`). Heslo, `comm_id`, prihlasovacie a registračné údaje nikdy.
- [x] **6. Zablokovanie cudzieho účtu (DoS)** – `app/Services/Authenticator.php:111`
  Lockout rastie ako `pow(2, n)` bez stropu – po ~20 zlých pokusoch je účet zamknutý na dni. Pri veľkom `n` vznikne float a `setTimestamp()` hodí TypeError.
  **Oprava:** `min(2 ** min($n, 20), LOCKOUT_MAX_SECONDS)`, nová konštanta `LOCKOUT_MAX_SECONDS = 900` (max. 15 min).
- [x] **29. Presun grafu inému užívateľovi** – `app/Presenters/ViewPresenter.php:158` (`actionEdit`)
  Vlastník grafu sa kontroluje, ale do DB sa zapíše celý POST – užívateľ si môže vo svojom grafe prepísať `id_user_main` (presunúť graf inému užívateľovi) alebo `id`. (Doplnené pri kontrole ostatných presenterov.)
  **Oprava:** do DB idú len stĺpce `VIEW_EDIT_FIELDS` (`name`, `vdesc`, `token`, `vorder`, `render`, `allow_compare`, `app_name`); `id_user_main` sa nastavuje len pri vytvorení na prihláseného užívateľa. Neplatný JSON → 400.

## 🔴 Kritické – funkčnosť

- [x] **7. Grafy podľa view nefungujú** – `app/Services/ChartDataSource.php:437-480` (`getView()`)
  - SQL používa staré stĺpce `vd.view_id` a `view_source_id`, premenované v `sql/change.sql` na `id_view` a `id_view_source`.
  - `$this->pv_sensors` sa nikde nenastavuje (chýba v konštruktore aj inject) → volanie na `null`.
  - Týka sa `renderChart/Line/Bar/Coverage/Avgtemp/Avgyears/View`.
  **Oprava:** SQL používa `id_view` / `id_view_source`; `PV_Sensors` sa odovzdáva cez konštruktor `ChartDataSource`. Chýbajúci senzor vo view → výnimka (namiesto vloženia poľa s 404 ako senzora).
- [x] **8. Staré názvy stĺpcov v `app/Services/InventoryDataSource.php`**
  - `view_id`, `view_source_id` – riadky 122–142 a 212–254
  - `views.user_id` (správne `id_user_main`) – riadok 254
  **Oprava:** všetky dotazy prepísané na `id_view`, `id_view_source`, `views.id_user_main`. V SELECT-och sa `id_user_main` vracia ako `user_id`, aby kód, ktorý ho číta, fungoval bez zmeny. `updateViewItem()` prijme vstup `id_view_source` aj starý `view_source_id`.
- [x] **9. Mazanie zariadenia so senzormi spadne** – `app/Model/PV_Devices.php:201`
  `$this->sumdata->where()` na `PV_Sumdata`, ktorý metódu `where()` nemá.
  **Oprava:** `measures` a `sumdata` sa mažú jedným dotazom pre všetky senzory zariadenia (neskôr nahradené kompletným mazaním v bode 30).
- [x] **10. Uložené `Selection` sa opakovaným `where()` nabaľujú** – `app/Model/PV_Devices.php:42-43`
  - riadok 195: v cykle sa podmienky `sensor_id` skladajú cez AND → merania sa zmažú len pre prvý senzor
  - riadky 54 a 110: pri viacerých volaniach v jednom requeste zlé výsledky
  - rovnaký problém `app/Model/Views.php:31` (`$view_detail`)
  **Oprava:** `PV_Devices` si drží `Explorer` a novú `Selection` vytvára metóda `devices()`; `Views` má namiesto verejnej vlastnosti `$view_detail` privátnu metódu `viewDetail()`.
- [x] **11. `PV_Devices::getDevice()` pri nenájdení vracia pole `['status'=>404]`** (pravdivé) – `if (!$device)` nikde nezaberie.
  **Oprava:** nová metóda `PV_Devices::isFound()`; nahradila `if (!$device)` na 6 miestach (Devices, Sensors, Json, Gallery presenter).
- [x] **12. Úprava zariadenia vždy zlyhá a odhlási užívateľa** – `app/Presenters/DevicesPresenter.php:162-174`
  `getDevice()` vráti `VDevice` s `attrs` ako pole → `$device->attrs->user_id` je `null` → podmienka „cudzie zariadenie“ platí vždy. Aj `->attrs->update()` na poli by spadlo.
  Duplicitná kópia: `app/Presenters/SensorsPresenter.php:215`.
  **Oprava:** `DevicesPresenter::actionEdit` načíta riadok cez `getDeviceSimple()`, vlastníka kontroluje na ňom, ukladá cez `updateDevice()`. Z formulára sa berú len `EDIT_FIELDS` (`name`, `desc`, `passphrase`, `monitoring`, `json_token`, `blob_token`, `config_ver`, `config_data`); prázdna passphrase pri úprave = nemeniť, pri vytvorení je povinná; duplicitný názov → zrozumiteľná chyba. `SensorsPresenter::actionEdit` len presmeruje (`forward`) na `Devices:edit`.
- [x] **13. Graf pokrytia spadne** – `app/Presenters/ChartPresenter.php:1068, 1104-1105`
  `$item->sensors[0]` je pole, používa sa ako objekt (`->first_login`) a posiela sa do `loadCoverageSeries`/`drawCoverageSeries`, ktoré očakávajú `ViewItem` (TypeError). Na `ViewItem` sa čítajú neexistujúce `id_sensor_classes` a `desc` (riadky 961, 1002).
  **Oprava:** obe funkcie berú senzor ako `array` a čítajú kľúče poľa. Prvý rok grafu sa určuje z najstaršieho záznamu senzora v `sumdata` (nová `ChartDataSource::getSensorFirstDataDate()`); `first_login` je stĺpec `devices`, v senzore nie je. Senzor bez dát → začína aktuálnym rokom (už nie záporná výška obrázka).
- [x] **14. Štatistika impulzného senzora spadne** – `app/Presenters/SensorsPresenter.php:205`
  Volá `getMonthSummaryImp()`, ktorá v `ChartDataSource` neexistuje.
  **Oprava:** doplnená `ChartDataSource::getMonthSummaryImp()` – `SUM(sum_val)` po mesiacoch z denných súhrnov (`sum_type = 2`), rovnaký tvar ako `getMonthSummaryCont()` (`datum_mesic`, `suma`).
- [x] **15. `json/meteo` spadne** – `app/Presenters/JsonPresenter.php:136`
  `$lastDataTime->getTimestamp()` na reťazci (`'d.m.Y H:i:s'`). Ak senzor teploty nenájde, sú `$tempCurrent` a `$lastDataTime` nedefinované.
  **Oprava:** premenné inicializované (`null` / `0`); čas sa prevedie cez `DateTime::createFromFormat('d.m.Y H:i:s', …)`, platnosť dát `Y/N` sa počíta až z neho.
- [x] **16. OTA súbor sa nikdy nenájde** – `app/Presenters/CommPresenter.php:262`
  Hľadá `{device}_{id}.bin`, ale `app/Presenters/DevicesPresenter.php:250` ukladá `meno-xxxxx.ext` a názov drží v `updates.filename`.
  **Oprava:** `getUpdateFilename()` berie `www/data/` + `basename(updates.filename)`, starý formát `{device_id}_{id}.bin` len ako záloha. Neexistujúce `id` aktualizácie → riadna chyba (predtým pád na `null`).
- [x] **17. Export v crone nefunguje** – `app/Presenters/CrontaskPresenter.php:202`
  `$this->context` v presenteri neexistuje; výnimku `catch` len zaloguje.
  **Oprava:** služba sa berie z injektovaného `Nette\DI\Container` (`EXPORT_SERVICE = 'exportPlugin'`). Služba v configu neexistuje → export sa preskočí s varovaním v logu aj vo výsledku. Pri výnimke sa výsledok nastaví na `ERROR: …`.
- [x] **30. Zmazanie zariadenia/senzora s notifikáciami zlyhá** – `app/Model/PV_Devices.php:200` (`deleteDevice`), `app/Model/PV_Sensors.php` (`deleteSensor`)
  Tabuľka `notifications` má cudzie kľúče na `devices` (`id_devices`) aj `sensors` (`id_sensor`), ale pri mazaní sa notifikácie nemažú → DB vyhodí chybu integrity, ak zariadenie/senzor niekedy mal notifikáciu. V `deleteDevice` je navyše zariadenie v tom čase už s passphrase `'x'` a bez session (zmeny sa nevrátia).
  Bez cudzieho kľúča (zostanú osirelé): `updates` (vrátane súborov vo `www/data`), `blobs` zariadenia. (Doplnené pri overení prvej drobnosti.)
  **Oprava:** `deleteSensor()` maže aj notifikácie senzora a beží v transakcii. `deleteDevice()` beží celé v jednej transakcii (passphrase, session, `prelogin`, senzory cez `deleteSensor()`, notifikácie zariadenia, `updates`, `blobs`, zariadenie) – pri chybe sa vráti všetko. Súbory aktualizácií (`www/data`) a blobov (`data`) sa mažú až po commite (nová `deleteFiles()`). Neexistujúce zariadenie → výnimka. Senzory sa vyberajú cez `findBy` (nie `getDeviceSensors()`, ktorý prepisoval `warning_icon`).

## 🟠 Logické chyby

- [x] **18. Notifikácie min/max** – `app/Presenters/CrontaskPresenter.php:253-350`
  - Ak je alarm už aktívny, `$out['warn_max_fired']` ostane `null` → oneskorená notifikácia (`warn_*_after`) sa nikdy nepošle.
  - Ukladajú sa vždy všetky polia → zmena jedného alarmu vynuluje stav druhého.
  - `checkLastDataTs()` (riadok 341) vracia aj `warn_max_sent`, `warn_min_fired`, `warn_min_sent` (copy-paste) → „neprichádzajú dáta“ zmaže stav min alarmu.
  **Oprava:** kontroly vracajú len zmenené polia (`[]` = bez zmeny). Max a min spracúva jedna funkcia `checkLimit()`, stav `warn_*_fired` / `warn_*_sent` číta z DB, takže oneskorená notifikácia sa pošle aj pri neskoršom behu. `checkLastDataTs()` vracia len `warn_noaction_fired`. Nenastavený `warn_*_val` → kontrola sa preskočí; nenastavený `warn_*_val_off` → použije sa limit. Texty v logu a typy notifikácií (±1, ±2, ±4) bez zmeny.
- [x] **19. Hodnota 0 sa nekontroluje** – `app/Presenters/CrontaskPresenter.php:378` (`$value_out != null`).
  **Oprava:** `last_out_value !== null`.
- [x] **20. Zlý súčet varovaní v crone** – `app/Presenters/CrontaskPresenter.php:397`
  `$zapisWarningy` sa v cykle nuluje → správa ukáže len posledný senzor; bez senzorov je nedefinovaná.
  **Oprava:** samostatné počítadlá; výstup `Checked N sensors, M with changed warnings.`
- [x] **21. Detaily view sa pri mazaní užívateľa nezmažú** – `app/Model/Views.php:115`
  Chýba `->delete()` a stĺpec je zlý (`view_id` namiesto `id_view`).
  **Oprava:** `deleteViewsForUser()` maže `view_detail` podľa `id_view` (podotazom na views užívateľa) a až potom views. Opravené spolu s bodom 10.
- [x] **22. Neexistujúci senzor odhlási užívateľa** – `app/Model/PV_Sensors.php:184`
  `getSensor(..., true)` vráti pole s 404 (pravdivé) → chýba `user_id` → „cudzí senzor“ → logout.
  **Oprava:** `getAndCheckSensorAccess()` kontroluje `status != 200` → vráti 404 bez odhlásenia.
- [x] **23. `app/Model/User_main.php`**
  - `save()` má návratový typ `ActiveRow|null`, s `$return_as_array` vracia pole (TypeError).
  - Pri `$id = 0` nič nepridá (hoci to komentár sľubuje) a spadne na `null`.
  - `getUserBy(..., true)` spadne, ak užívateľa nenájde.
  **Oprava:** `save()` vracia `ActiveRow|array|null`, pri prázdnom `id` pridá záznam, pri neexistujúcom `id` vráti `null`. `getUserBy()` pri nenájdení vráti `null` / pole s 404. Null-safe (`?->`) aj `updateUserEnrollState()`, `deleteUserByEmailEnroll()`, `deleteUser()`.
- [x] **24. Impulzné senzory** – `app/Services/MsgProcessor.php:107-144`
  Pre triedu 3 je `$value_out` nedefinované → do DB ide `null`. Pri zlom vstupe `filter_var`/`createFromFormat` vrátia `false` a to sa uloží.
  **Oprava:** `processDataPV()` hodnotu neuloží a zapíše varovanie do logu pre triedu 3 (spracovanie je v kóde vypnuté), neplatné číslo a neplatný čas merania. Ostatné senzory v správe sa spracujú normálne.
- [x] **25. HTTP kód z výnimky** – `app/Presenters/CommPresenter.php:236`
  `setCode($e->getCode())` – výnimky z DB majú SQLSTATE (`'23000'`) → ďalšia chyba priamo v `catch`.
  **Oprava:** kód výnimky sa použije len ak je `int` 400–599, inak 400. Rovnaký kód ide aj do `status` v JSON.
- [x] **26. Prihlásenie nezaregistrovaného užívateľa → 500**
  `UserNotEnrolledException` dedí z `\Exception`, nie z `AuthenticationException`; `app/Presenters/UsersPresenter.php:96` ju nezachytí.
  **Oprava:** `actionLogIn` ju zachytí a vráti 403 „Registrácia ešte nebola dokončená…“. Chýbajúci/neplatný JSON pri prihlásení už nespôsobí warning.
- [x] **27. `app/Presenters/GalleryPresenter.php:43-46`**
  - `Config` nemá `$links` ani `$appName`; zápis do nedeklarovaného `$this->links` pri SmartObject spadne.
  - `$device['blob_token']` nesedí s návratovou hodnotou `getDevice()` (`VDevice`).
  **Oprava:** odstránený konštruktor a nepoužité vlastnosti; `links` z `ApiConfig` (`$this->config->getConfig('links')`). Nová `getDeviceWithToken()` (nájdenie + `hash_equals` tokenu) pre `renderShow` aj `renderBlob`, pracuje s `VDevice::$attrs`. Navyše opravený filter čiernych fotiek (zlá priorita `!` → teraz `str_contains($description, 'BLACK')`). **Stále chýbajú šablóny `app/templates/Gallery/`.**
- [x] **28. Mŕtvy kód `app/Services/RaDataSource.php`**
  `@inject` vlastnosti sa bez `inject: true` v službe nenastavia (`null`). Volá neexistujúce `PV_Devices::get()`, `find()`, `findOneBy()`. Používa ho len starý `MsgProcessor::process()`.
  **Oprava:** `PV_Sessions` a `PV_Devices` cez konštruktor; nepoužité `pv_sensors`, `pv_measures` odstránené. `get()->update()` → `updateDevice()`; `getDeviceInfoByLogin/ById` čítajú priamo tabuľku `devices` a vracajú `?ActiveRow`.

## 🟡 Drobnosti

- [x] `app/Model/PV_Devices.php:211` (`deleteDevice`, blok `if ($sens->count())`) – zariadenie bez senzorov sa zmaže, ale jeho `measures`/`sumdata` zostanú.
  **Nie je chyba:** `measures` aj `sumdata` majú cudzí kľúč na `sensors`, takže zariadenie bez senzorov nemôže mať dáta. Pri overovaní sa našiel bod 30.
- [x] `app/Services/Authenticator.php:133` – `date('Y-M-D H:m:s')`: `M`/`D` sú názvy mesiaca/dňa, `m` je mesiac, nie minúty.
  **Oprava:** `date('Y-m-d H:i:s')`.
- [x] `app/Presenters/CrontaskPresenter.php:415` – neuzavretý tag `<b>…<b>` v maile, `custom_text` sa neescapuje.
  **Oprava:** tagy uzavreté; všetky hodnoty z DB (názvy, popisy, text varovania, hodnota, jednotka, čas) sa do HTML vkladajú cez `htmlspecialchars`.
- [x] `app/Presenters/DevicesPresenter.php:63` – `$arr[1]` nedefinované, ak názov neobsahuje `:`.
  **Oprava:** `Strings::split(…, limit: 2)` a `$arr[1] ?? $dd['name']` – delí sa len na prvej dvojbodke (meno `a:b` zostane celé, ako pri šifrovaní passphrase).
- [x] `app/Model/PV_Updates.php:68` – ak súbor chýba, záznam v DB sa nezmaže.
  **Oprava:** chýbajúci súbor nebráni zmazaniu záznamu; chyba len ak existujúci súbor nejde zmazať. Názov cez `basename()`.
- [x] `app/Presenters/UsersPresenter.php:91` – chýba kontrola `$_post === null` pri neplatnom JSON.
  **Oprava:** `actionLogIn` (pri bode 26) a `actionPasswordChange` – neplatný/neúplný JSON → 400.
- [x] `app/Services/MailService.php:57` – `$this->latteFactory` neexistuje, `sendMail2()` spadne.
  **Oprava:** `createEmail()` renderuje cez existujúcu `createTemplate()` (TemplateFactory + LinkGenerator, fungujú `n:href`/`{link}`); nepoužitý import `LatteFactory` odstránený.
- [x] Nepoužitý kód: `MailService::createTemplate()` (teraz ho používa `createEmail()`), nepoužité vlastnosti v `GalleryPresenter`, nedosiahnuteľný kód za `sendJson()`/`terminate()` (14 miest).
  **Oprava:** odstránených 14 zbytočných `return;` / `$this->terminate();` za `sendJson()`/`sendResponse()`/`terminate()` (Chart, Comm, Devices, Gallery, Json, Sensors, Users presenter); každý riadok overený pred zmazaním.
- [ ] `CrontaskPresenter::processImages()` – ponechané, volanie je zakomentované s TODO (rozpracovaná funkcia).
- [x] `CrontaskPresenter.php` (`sendNotificationMails`) – predmet mailu je `$ps` (napr. „VAROVANIE: - zariadenie:senzor“); text „Hodnota príliš vysoká/nízka…“ v `$subject` sa nikde nepoužije.
  **Oprava:** predmet sa skladá raz pred telom: `<VAROVANIE / Koniec poplachu>: <udalosť> - <zariadenie>:<senzor>` (text udalosti cez `match` podľa typu); rovnaký text je v prvom odstavci mailu aj v logu. Zhodné telo pre typ 1 a 2 zlúčené.

## Treba overiť (zmeny správania)

- **Frontend (vuemeteo):** ukladanie užívateľa (bod 5), zariadenia (bod 12) a grafu (bod 29) prijíma len polia zo zoznamu – ostatné sa ticho ignorujú.
- **Firmvér:** `comm/update` vyžaduje `x-ra-1: <session_id>:<session_hash>` a session nesmie byť staršia ako 1 deň (bod 2).
- **Firmvér:** odpoveď `comm/update` posiela v hlavičke `x-ra-1` SHA256 súboru ako **hex reťazec (64 znakov, malé písmená)** namiesto 32 binárnych bajtov – binárna hodnota s `\r`/`\n`/`\0` sa v PHP hlavičke nedala odoslať (~30 % súborov). Firmvér musí hash porovnávať ako hex.
- **Verejné zariadenie:** `Sensors:measureslast` je bez prihlásenia dostupné len pre senzory zariadenia id 1 (bod 4).
- **masterPassword:** do logu `pv-conn` sa pred opravou bodu 1 zapisoval masterPassword aj správne hashe – staré logy skontrolovať/zmazať, zvážiť výmenu hesla (vyžaduje úpravu firmvéru).
- **Export v crone:** služba `exportPlugin` nie je v `config/services.neon` – export sa nevykonáva (bod 17).
- **Galéria:** chýbajú šablóny `app/templates/Gallery/` (bod 27).
- **`deleteDevice()`** dnes nevolá žiadny presenter; cesta k blobom `data/` prevzatá z `GalleryPresenter` (bod 30).
- **Lockout** po zlých heslách je max. 15 min (`Authenticator::LOCKOUT_MAX_SECONDS`, bod 6).

## Poznámka

Hlásenia PHPStanu ku `IIdentity::$email/prefix…`, `Image::dashedLine()` a `Image::line(int)` sú falošné – `SimpleIdentity` aj `Image` fungujú cez magické metódy.
