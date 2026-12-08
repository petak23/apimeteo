# Projekt: Meteostanica API (PHP / Nette Framework)

## 1. Prehľad a tech stack
- **Účel:** REST/JSON API pre správu meteostaníc, zber dát zo senzorov, generovanie štatistík/grafov a správu používateľov.
- **Tech stack:** PHP 8.x (`declare(strict_types=1);` vo všetkých súboroch), Nette Framework (DI, Database Explorer, Security, Schema).
- Nikdy nečítaj ani neindexuj priečinky: `vendor/`, `node_modules/`, `temp/`, `.git/`. `.github/`
- **Testovanie a analýza:** Nette Tester, PHPStan.
- **Štruktúra projektu:**
  - `app/Presenters/` – API endpointy, validácia vstupov, JSON odpovede
  - `app/Model/` – biznis logika, práca s `Nette\Database\Explorer`, agregácia štatistík
  - `app/Services/` – implementácia `Nette\Security\Authenticator` / `Authorizator`, správa identít a oprávnení
  - `config/` – NEON konfiguračné súbory a registrácia služieb
  - `tests/` – testy pre Nette Tester (`*.phpt`)
	- `app/templates/` – šablóny Nette Latte pre priamy výstup do prehliadača
	- `app/Router/` – smerovanie requestov

## 2. Kľúčové príkazy
Po každej úprave kódu spusti relevantné kontroly na overenie funkčnosti a typovej bezpečnosti:
- **Statická analýza:** `vendor/bin/phpstan analyse` (konfigurácia `phpstan.neon`, level 5). Existujúce chyby sú v `todo_2026-11-28.md` (bod 14); nová úprava nesmie pridať ďalšie.
- **Testy:** `vendor/bin/tester tests`
- **Vymazanie Nette cache (pri zmene DI/NEON):** `rm -rf temp/cache/*`

## 3. Pravidlá pre úpravu existujúceho kódu (KRITICKÉ)
- **Minimálny zásah:** Upravuj iba súbory a metódy priamo súvisiace so zadaním. Nerefaktoruj okolitý funkčný kód, pokiaľ o to výslovne nepožiadam.
- **Zachovanie spätnej kompatibility API:** Nemeň štruktúru existujúcich JSON odpovedí, názvy kľúčov ani HTTP stavové kódy bez predchádzajúceho potvrdenia.
- **Nette konvencie:**
  - Využívaj constructor injection a autowiring v `config/services.neon`. Nepoužívaj statické volania ani priame vyťahovanie služieb z kontajnera.
  - Vstupné dáta validuj cez `Nette\Schema\Expect` alebo dedikované DTO objekty.

## 4. Práca s databázou a bezpečnosťou
- **Nette Database Explorer:**
  - Využívaj `Nette\Database\Explorer` (`$this->explorer->table(...)`).
  - Všetky parametre do `where()` predávaj bezpečne cez zástupné znaky (`?`), nikdy nespájaj reťazce priamo do SQL.
  - Pre PHPStan správne typuj `ActiveRow` (napr. cez PHPDoc `@property-read` alebo dedikované DTO/Selection triedy), aby analýza prešla bez chýb.
- **Nette Security:**
  - Prihlasovanie a roly rieš cez štandardné `Nette\Security\User` a `SimpleIdentity`.
  - Každý endpoint pre správu zariadení alebo čítanie dát musí overiť vlastníctvo stanice/senzora voči `$user->getId()` (alebo skontrolovať rolu cez `$user->isInRole(...)`).
  - Nikdy nevypisuj heslá, hash hesiel ani API tokeny zariadení v JSON odpovediach či logoch.

## 5. Pracovný postup (Optimalizácia pre Claude Pro)
- **Najprv plán:** Pred úpravou kódu stručne popíš, ktoré súbory zmeníš a prečo. Počkaj na schválenie, ak ide o zásah do viac ako 2 súborov alebo zmenu databázy.
- **Stručnosť:** Odpovedaj vecne po slovensky, bez zdĺhavých úvodov a vysvetľovania základov Nette/PHP.
- **Databáza:** Nikdy neupravuj existujúce databázové migrácie. Ak je potrebná zmena schémy, navrhni nový SQL migračný skript a upozorni ma naň.
- Ak niečo nejde, pozri `log/exception.log` a `log/error.log` (Tracy).
- Správa každého commitu začína dátumom commitu vo formáte `yyyy-mm-dd`, napr. `2026-12-07 Oprava oprávnení pri úprave transakcií`.

## 6. Schválené výnimky z pravidiel
Tieto odchýlky sú zámerné. Neopravuj ich a nenavrhuj ich zmenu, pokiaľ o to výslovne nepožiadam.
- **Passphrase zariadenia v JSON (výnimka z §4):** `Devices:device` (`app/Presenters/DevicesPresenter.php`) vracia dešifrovanú `passphrase` zariadenia. Je to povolené len preto, že endpoint pred dešifrovaním overuje vlastníka (`requireOwner()`). Pri úprave tohto endpointu kontrolu vlastníctva zachovaj. Passphrase nikdy nepíš do logov ani do žiadnej inej odpovede.
- **Tokeny zariadenia v JSON (výnimka z §4):** `Devices:device` vracia aj `json_token` a `blob_token` (a odkazy `jsonUrl`, `jsonUrl2`, `blobUrl`), opäť len po `requireOwner()`. Frontend ich potrebuje na zobrazenie a editáciu (pri chýbajúcom tokene by vygeneroval nový). Iné odpovede ich vracať nesmú (`PV_Devices::withoutSecrets()`).
- **Časové pečiatky a formát dátumu:** Časová zóna aplikácie je `Europe/Prague` (`app/Bootstrap.php`). Časové pečiatky sa v DB ukladajú v tomto lokálnom čase, **nie v UTC** (`data_time`, `server_time`, `last_data_time` aj ďalšie). Firmvér posiela a API vracia dátum vo formáte `d.m.Y H:i:s`, nie ISO 8601. Nemeň to, inak by sa rozbila kompatibilita s uloženými dátami, firmvérom aj frontendom (vuemeteo). Nový kód má používať rovnakú časovú zónu a formát ako okolitý kód.
