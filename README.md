# DNC Domain Inspector — plugin do Mautica 5/6

Nowa pozycja w menu panelu **„Wypisani wg domen”** (`/s/dnc-domains`):

- lista wszystkich kontaktów z blokadą komunikacji (Do Not Contact): wypisani, odbici (bounce), zablokowani ręcznie,
- tabela najczęstszych domen e-mail z liczbą blokad i podziałem na przyczyny; kliknięcie domeny filtruje listę,
- filtry: domena (podpowiedzi z listy; `.gov.pl` z kropką = domena z poddomenami), przyczyna (1 wypisany, 2 bounce, 3 ręcznie), kanał (e-mail, SMS), szukanie po e-mailu/imieniu/nazwisku, sortowanie, liczba na stronie,
- eksport przefiltrowanej listy do CSV (UTF-8 z BOM, separator `;` albo `,`, zabezpieczenie przed formułami w Excelu),
- przycisk **„Przywróć”** (usunięcie blokady) z potwierdzeniem i tokenem CSRF — tylko dla osób z prawem edycji kontaktu; blokada jest zdejmowana przez model Mautica (`DoNotContact::removeDncForContact`), więc zostaje ślad w historii kontaktu.

Uprawnienia: `lead:leads:viewother` widzi wszystko, `lead:leads:viewown` tylko swoje kontakty, przywracanie wymaga `lead:leads:editown` / `editother` dla danego kontaktu.

Wymagania: Mautic 5.x lub 6.x, MySQL/MariaDB. Plugin nie tworzy tabel (czyta `lead_donotcontact` i `leads`, z uwzględnieniem prefiksu tabel).

## Instalacja

### A. Przez git (najprościej)

W katalogu głównym Mautica (tam, gdzie są `app/`, `plugins/`, `bin/`):

```bash
cd plugins
git clone https://github.com/ziemowit-gil/mautic-dnc-domain.git MauticDncDomainBundle
cd ..
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

Nazwa katalogu musi brzmieć dokładnie `MauticDncDomainBundle`.

### B. Z archiwum ZIP

Pobierz ZIP z GitHuba, rozpakuj, zmień nazwę katalogu na `MauticDncDomainBundle`, wgraj do `plugins/` i uruchom te same dwie komendy `cache:clear` i `mautic:plugins:reload`.

### C. Przez Composer (instalacja Mautica z `composer.json`)

```bash
composer config repositories.dncdomain vcs https://github.com/ziemowit-gil/mautic-dnc-domain.git
composer require ziemowit-gil/mautic-dnc-domain-bundle:dev-main
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

### Po instalacji

1. W panelu: **Ustawienia (zębatka) → Wtyczki** — na liście pojawia się „DNC Domain Inspector” (można też kliknąć „Zainstaluj/aktualizuj wtyczki”, co robi to samo co `mautic:plugins:reload`).
2. Odśwież panel — w menu po lewej jest „Wypisani wg domen”.
3. Jeśli pozycji nie ma: sprawdź prawa do plików (Apache musi czytać pliki, `644` / katalogi `755`) i wyczyść cache jeszcze raz.

### Aktualizacja

```bash
cd plugins/MauticDncDomainBundle && git pull && cd ../..
php bin/console cache:clear
```

### Odinstalowanie

Usuń katalog `plugins/MauticDncDomainBundle`, potem `cache:clear` i `mautic:plugins:reload`. Plugin nie zostawia nic w bazie.
