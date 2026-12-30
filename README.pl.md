# Sylius Autopay Plugin

[English version](README.md)

Bramka płatności online Autopay (dawniej Blue Media) dla Sylius 2, oparta na Sylius Payment Requests.
Nie korzysta z Payum.

## Funkcje

- Strona płatności Autopay (przekierowanie) w checkoucie sklepu i w Sylius API. Transakcja jest rozpoczynana
  po stronie serwera, więc kwota nie przechodzi przez przeglądarkę.
- Stan płatności zmienia się dopiero po odczycie transakcji z API Autopay i sprawdzeniu jej z płatnością Sylius
  (identyfikator serwisu, OrderID, kwota i waluta). ITN (powiadomienie Autopay) tylko uruchamia to sprawdzenie,
  a powrót klienta z Autopay nigdy nie jest dowodem zapłaty.
- ITN i ISTN są weryfikowane dwa razy (hash porównywany przez `hash_equals`), a odpowiedź to podpisane potwierdzenie,
  którego oczekuje Autopay.
- Powtórzone i spóźnione ITN-y nie zmieniają wyniku i nigdy nie opłacają zamówienia dwa razy.
- Pełne zwroty z panelu administracyjnego. Ich status przychodzi w powiadomieniach ISTN albo odczytuje go polecenie
  konsoli; zwroty zrobione w panelu Autopay, także częściowe, są zapisywane z ISTN.
- Anulowanie płatności w Syliusie anuluje jej otwarte transakcje w Autopay.
- Strona zamówienia w panelu admina pokazuje przy płatności transakcję Autopay (OrderID, RemoteID, status), zwroty i ostrzeżenia.
- Dane dostępowe są szyfrowane przez Syliusa i nie trafiają do logów.

Poza zakresem: wybór kanału płatności (bramki) w sklepie, BLIK level 0, karty i płatności cykliczne,
zwroty częściowe zlecane z Syliusa.

Plugin opiera się na zachowaniu Autopay, które częściowo nie jest jeszcze potwierdzone; zob.
[Założenia jeszcze niepotwierdzone w środowisku testowym Autopay](#założenia-jeszcze-niepotwierdzone-w-środowisku-testowym-autopay).
Fakty, założenia (A1–A5) i sposób ich sprawdzenia opisuje [docs/autopay.md](docs/autopay.md).

## Wymagania

| Sylius  | PHP     | Symfony                                   |
|---------|---------|-------------------------------------------|
| 2.2.12+ | 8.2–8.4 | 6.4, 7.4                                  |
| 2.3.2+  | 8.3–8.5 | 6.4, 7.4, 8.x (8.x wymaga PHP 8.4+)       |

Plugin wymaga Syliusa 2.2.12+ lub 2.3.2+, bo wcześniejsze wydania mają błędy Syliusa w przepływie płatności: przed
2.2.12 i 2.3.2 ponowna płatność w sklepie tą samą metodą po dwóch nieudanych żądaniach płatności może skończyć się
błędem HTTP 500 (`NonUniqueResultException` w Syliusie); przed 2.2.10 Sylius nie deklaruje konfliktu
z `doctrine/orm` 3.7+, z którym anulowanie żądania płatności kończy się błędem; a przed 2.2.9 Shop API przyjmuje akcję
`refund` żądania płatności. Używaj najnowszego wydania 2.2.x lub 2.3.x: starsze wydania mają znane podatności
(Composer odmawia ich instalacji, jeśli nie wyłączysz blokady bezpieczeństwa).

Stan na 2026-12-30: Composer nie wykona też nowej instalacji na Symfony 6.4 bez wyłączenia blokady bezpieczeństwa, bo
wydania API Platform obsługujące Symfony 6.4 mają znane podatności. Używaj Symfony 7.4 lub nowszego.

API Platform 5.1 nie jest jeszcze obsługiwane: z Syliusem 2.3.5 alias API Platform
`ApiPlatform\Metadata\UriVariablesFromIriInterface` wskazuje klasę Syliusa, która nie implementuje tego interfejsu,
a z Syliusem 2.3.6 dzieje się to samo, gdy `api-platform/metadata` 5.1 jest zainstalowane z `api-platform/symfony` 5.0.
Dlatego plugin deklaruje `conflict` z `api-platform/metadata` 5.1+, którego wymaga każdy komponent API Platform 5.1.

Sklep (`SyliusShopBundle`), panel administracyjny (`SyliusAdminBundle`) i Twig Hooks są opcjonalne, więc plugin
działa też w aplikacjach udostępniających tylko API.

Maszyna stanów `sylius_payment` musi używać adaptera Symfony Workflow (domyślnego w Syliusie). Zwroty i anulowania
są wysyłane do Autopay z listenerów zdarzeń `workflow.sylius_payment.completed.refund`
i `workflow.sylius_payment.completed.cancel`. Przy adapterze winzou dla `sylius_payment`
(`winzou_state_machine` w `sylius_state_machine_abstraction.graphs_to_adapters_mapping` lub `default_adapter`)
zwroty z Syliusa nie trafiają do Autopay i trzeba je wykonać w panelu Autopay.

## Instalacja

1. Zainstaluj pakiet:

   ```bash
   composer require refberg/sylius-autopay-plugin
   ```

2. Zarejestruj bundle w `config/bundles.php`, jeśli nie zrobił tego Symfony Flex:

   ```php
   Refberg\SyliusAutopayPlugin\RefbergSyliusAutopayPlugin::class => ['all' => true],
   ```

3. Upewnij się, że istnieje klucz szyfrowania konfiguracji bramek (Sylius tworzy go przy instalacji):

   ```bash
   bin/console sylius:payment:generate-key
   ```

4. Tylko w aplikacjach bez sklepu: zaimportuj trasę powiadomień o płatnościach, którą Sylius w innym przypadku
   importuje razem z trasami sklepu, w `config/routes/sylius_payment.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Bez tej trasy Autopay nie dostarczy ITN-ów, a w aplikacji z panelem administracyjnym nie wyświetli się strona edycji
   metody płatności Autopay (pokazuje adres ITN). Klienci API muszą też przesłać `return_url` w payloadzie (zob. [API](#api)).

5. Zaplanuj sprawdzanie statusu zwrotów, np. co godzinę, także gdy Autopay wysyła ISTN dla Twojego serwisu (zob.
   [Konfiguracja](#konfiguracja)): przy ostatnim ISTN Autopay może jeszcze zwracać status „w toku”, a żądanie zwrotu,
   które nie dotarło do Autopay, trzeba ponowić:

   ```bash
   bin/console refberg:autopay:refresh-refunds
   ```

Migracje bazy nie są potrzebne. Plugin trzyma swoje dane w `sylius_payment.details`.

## Konfiguracja

W panelu administracyjnym wybierz **Konfiguracja → Metody płatności → Utwórz → Autopay** i uzupełnij:

| Pole              | Nazwa w Autopay                                              |
|-------------------|--------------------------------------------------------------|
| Środowisko        | testowe (`testpay.autopay.eu`) lub produkcyjne (`pay.autopay.eu`) |
| Identyfikator serwisu | `ServiceID`                                              |
| Klucz współdzielony | klucz współdzielony serwisu                                |
| Funkcja skrótu    | funkcja skrótu serwisu (domyślnie SHA-256)                   |
| Waluta serwisu    | jedyna waluta serwisu (domyślnie PLN)                        |

Autopay obsługuje jedną walutę na identyfikator serwisu. Metoda jest oferowana tylko dla płatności w ustawionej walucie;
dla innych walut utwórz kolejną metodę płatności z innym identyfikatorem serwisu.

Klucz współdzielony nie jest pokazywany po zapisaniu. Zostaw pole puste, aby nie zmieniać zapisanej wartości.

Autopay wysyła ITN na adres ustawiony dla identyfikatora serwisu, a nie na adres przekazany z transakcją.
Przekaż Autopay adres `https://<twój-sklep>/payment-methods/<KOD_METODY_PŁATNOŚCI>`; widać go na stronie edycji
metody płatności. Domena musi mieć publicznie zaufany certyfikat z pełnym łańcuchem i TLS 1.2 lub 1.3.

**ISTN** (powiadomienia o rozliczeniach i zwrotach) jest opcjonalne i domyślnie wyłączone; Autopay włącza je na prośbę
sprzedawcy. Poproś Autopay o jego włączenie (najlepiej ze wszystkimi statusami) na ten sam adres. Dzięki ISTN plugin
zwykle od razu poznaje wynik zwrotów i widzi zwroty zrobione w panelu Autopay. Bez ISTN zwroty zrobione w panelu Autopay
nie trafiają do Syliusa. W obu przypadkach zaplanuj polecenie `bin/console refberg:autopay:refresh-refunds` (zob.
[Instalacja](#instalacja)), które aktualizuje status zwrotów zleconych z Syliusa.

### Parametry kontenera

| Parametr                               | Domyślnie | Znaczenie                                                                 |
|----------------------------------------|-----------|---------------------------------------------------------------------------|
| `refberg_autopay.http_timeout`         | `15.0`    | Limit bezczynności zapytań do Autopay, w sekundach.                       |
| `refberg_autopay.transaction_validity` | `0`       | Ile sekund można opłacić rozpoczętą transakcję (`ValidityTime`, maks. 31 dni); `0` zostawia domyślne 6 dni Autopay. |
| `refberg_autopay.allowed_return_hosts` | `[]`      | Hosty, na które może wskazywać `return_url` z API, oprócz hosta kanału zamówienia. |

```yaml
parameters:
    refberg_autopay.http_timeout: 30.0
    refberg_autopay.transaction_validity: 86400
```

Ruch do Autopay idzie przez serwis `refberg_autopay.http_client` (alias `http_client`), który można nadpisać,
np. żeby użyć proxy.

### Metoda płatności tworzona poza panelem administracyjnym

Metoda Autopay tworzona w fixture'ach, migracjach lub kodzie musi mieć `usePayum` ustawione na `false`.
Sylius domyślnie ustawia `true`; formularz w panelu wyłącza to sam dla bramek bez fabryki Payum. Przy `usePayum: true`
sklep przekazuje płatność do Payum zamiast do pluginu, więc strona płatności nie działa, a Sylius nie szyfruje
konfiguracji bramki.

```yaml
sylius_fixtures:
    suites:
        default:
            fixtures:
                payment_method:
                    options:
                        custom:
                            autopay:
                                code: AUTOPAY
                                name: Autopay
                                gatewayName: autopay
                                gatewayFactory: !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::FACTORY_NAME
                                gatewayConfig:
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_ENVIRONMENT: sandbox
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_SERVICE_ID: '...'
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_SHARED_KEY: '...'
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_HASH_ALGORITHM: sha256
                                usePayum: false
                                enabled: true
                                channels: [FASHION_WEB]
```

Przykład w kodzie znajdziesz w [README.md](README.md#creating-the-payment-method-outside-the-admin-panel).

## Jak to działa

### Sklep

1. Klient składa zamówienie i klika **Zapłać**. Plugin rozpoczyna transakcję Autopay w tle (każda próba dostaje
   nowy `OrderID`) i przekierowuje klienta na stronę Autopay.
2. Po płatności klient wraca do sklepu (`/order/after-pay/{hash}`). Plugin odczytuje status transakcji z API Autopay;
   parametry adresu powrotu są ignorowane. Dopóki Autopay przetwarza płatność, klient widzi stronę podziękowania,
   a płatność pozostaje nieopłacona.
3. Autopay wysyła ITN na `/payment-methods/{code}`. Płatność jest kończona, gdy API Autopay potwierdzi `SUCCESS`;
   po `FAILURE` pozostaje nieopłacona.

Ponowne otwarcie strony płatności używa trwającej transakcji zamiast rozpoczynać nową. Gdy ITN albo sprawdzenie
statusu zastanie transakcję w stanie `SUCCESS`, jej żądanie płatności capture jest kończone. Po `FAILURE` żądanie
capture pozostaje w toku, więc **Zapłać** odsyła klienta do tego samego `OrderID`, który nadal można opłacić, zamiast
rozpoczynać drugą transakcję.

### API

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{
    "paymentId": 123,
    "paymentMethodCode": "AUTOPAY",
    "payload": {"return_url": "https://app.example/payment/return"}
}
```

`responseData.redirect_url` to strona Autopay. `return_url` jest opcjonalny, gdy sklep jest zainstalowany; bez sklepu
żądanie bez `return_url` kończy się błędem, a Autopay nie jest wywoływany. Status sprawdzisz żądaniem z `"action": "status"`:
`responseData.payment_state` to stan płatności w Syliusie, `responseData.autopay_status` status w Autopay
(`PENDING`, `SUCCESS` lub `FAILURE`).

### Zasady zmiany stanu płatności

| Status OrderID w Autopay | Płatność w Syliusie                                                    |
|--------------------------|------------------------------------------------------------------------|
| `PENDING`                | bez zmian (`new`)                                                      |
| `SUCCESS`                | `completed`, jeden raz                                                 |
| `FAILURE`                | bez zmian (`new`): klient może jeszcze opłacić ten sam `OrderID`        |

Klient może na stronie Autopay ponowić próbę dla tego samego `OrderID`. `OrderID` ma status `SUCCESS`, gdy którakolwiek
próba się powiodła. Autopay wysyła `FAILURE` od razu, gdy klient opuści stronę bez wyboru kanału, a link nadal działa,
więc plugin nigdy nie oznacza płatności jako nieudanej: nieudanej płatności nie dałoby się zakończyć późniejszą wpłatą
i pieniądze zostałyby pobrane za nieopłacone zamówienie. Klient ponawia płatność ze strony zamówienia; nieopłacone
zamówienia anuluje Sylius (`sylius:cancel-unpaid-orders`), co anuluje też transakcje w Autopay. Gdy opłacono więcej niż
jedną próbę tego samego `OrderID`, płatność jest kończona raz i dostaje ostrzeżenie `duplicate_payment`.

Gdy transakcja opłaci płatność, pozostałe transakcje tej płatności, które można jeszcze opłacić (druga karta, drugie
kliknięcie **Zapłać**), są anulowane w Autopay. Plugin prosi Autopay o anulowanie także transakcji z `FAILURE`:
próba, którą klient zaczął tam ponownie i która czeka na płatność, zostaje anulowana. Jeśli taka transakcja i tak
zostanie opłacona, płatność dostaje ostrzeżenie `duplicate_payment`. Gdy Autopay odmówi rozpoczęcia transakcji albo
jest niedostępny, sklep pokazuje komunikat o błędzie i klient może spróbować ponownie.

Opłacona płatność nigdy nie wraca do wcześniejszego stanu. Gdy opłacona zostanie druga transakcja tej samej płatności,
zamówienie nie jest opłacane drugi raz: plugin zapisuje ostrzeżenie `duplicate_payment` w szczegółach płatności
(`refberg_autopay.warnings`) i loguje błąd krytyczny (`critical`) na kanale `autopay`. Taką transakcję zwróć ręcznie
w panelu Autopay.

Gdy klient po przekierowaniu do Autopay zmieni metodę płatności, transakcja rozpoczęta wcześniej pozostaje powiązana
z płatnością. Jej ITN albo powrót klienta z Autopay kończy płatność, gdy API Autopay potwierdzi wpłatę; plugin przywraca
opłaconą metodę Autopay, zapisuje ostrzeżenie `paid_with_previous_payment_method` i loguje ostrzeżenie, więc zwroty
z Syliusa trafiają do Autopay. Żądanie `status` przez API z nową metodą sprawdza tylko transakcje jej identyfikatora serwisu.

ITN bez poprawnego hasha albo innego serwisu dostaje HTTP 400 i nie jest zapisywany. Poprawnie podpisany ITN transakcji,
której nie zna żadna płatność Syliusa, jest potwierdzany i logowany jako błąd, żeby Autopay nie ponawiał go przez dni. Gdy API Autopay jest niedostępne, odpowiada HTTP 5xx albo odrzuca dane dostępowe pluginu, endpoint odpowiada
HTTP 5xx i Autopay ponawia ITN. **Działa to tylko przy synchronicznym transporcie payment requestów**
(`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN=sync://`, domyślnie w Syliusie): przy transporcie asynchronicznym ITN jest
potwierdzany przed przetworzeniem i Autopay go nie ponowi. Pozostałe błędy (np. niezgodna kwota) są trwałe: ITN jest
potwierdzany, a przyczyna zostaje zapisana w payment requeście.

### Zwroty

Kliknij **Zwrot** przy opłaconej płatności Autopay w panelu. Plugin zleca zwrot kwoty płatności pomniejszonej
o nieanulowane zwroty (także te z panelu Autopay). `MessageID` powstaje z identyfikatora payment requestu, więc
ponownie dostarczone żądanie nie zwraca pieniędzy drugi raz.

Autopay realizuje zwroty asynchronicznie (do 30 minut), a przyjęty zwrot może się jeszcze nie udać. Wynik plugin
zapisuje z ISTN, jeśli Autopay je wysyła, albo odczytuje poleceniem `bin/console refberg:autopay:refresh-refunds`
(opcja `--days`, domyślnie 30).

Sylius od razu oznacza płatność jako zwróconą. Plugin zapisuje zwrot przed wywołaniem Autopay. Gdy Autopay jest
niedostępny (timeout, HTTP 5xx), zwrot zostaje w stanie `REQUESTING`, a `refberg:autopay:refresh-refunds` zleca go
ponownie z tym samym `MessageID`, którego Autopay nigdy nie realizuje dwa razy. Jeśli Autopay odrzuci zwrot albo zwrot nie
uda się później (ISTN `FAILURE` albo status `CANCELED_*`), plugin zapisuje go jako anulowany i loguje błąd; płatność
pozostaje `refunded` – zwróć pieniądze ręcznie w panelu Autopay. Anulowany zwrot, który Autopay jednak zrealizuje
(np. po ponowieniu przez support), zostaje zapisany jako zrealizowany tylko z jego ISTN `SUCCESS`;
`refberg:autopay:refresh-refunds` nie odczytuje ponownie statusu anulowanego zwrotu. Wyjątek: gdy anulowany zwrot nie
był jeszcze powiązany z `remoteOutID`, ISTN `SUCCESS` bez `orderOutID` nie da się do niego dopasować i zostaje zapisany
jako osobny zwrot z panelu Autopay (`external`); anulowany pozostaje anulowany, więc kwota liczy się raz.

Jeśli powiadomienie Autopay zmieniło stan płatności po jej wczytaniu (np. ISTN pełnego zwrotu zleconego w panelu
Autopay), stan zapisany przez powiadomienie zostaje: zwrot albo kończy się bez wywołania Autopay, bo powiadomienie już
zapisało zwrot, albo kończy się wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API, strona błędu w panelu
administracyjnym) bez zapisu czegokolwiek; odśwież stronę i sprawdź płatność ponownie.

### Zwroty zrobione w panelu Autopay

Przy włączonym ISTN zwrot opłaconej transakcji, którego Sylius nie zlecał, jest zapisywany w szczegółach płatności jako
zewnętrzny (`external`), także częściowy. Gdy zrealizowane zwroty pokryją całą kwotę, płatność przechodzi w `refunded`
bez wysyłania kolejnego zwrotu do Autopay (payment request zwrotu kończy się z `covered_by_autopay_panel_refunds`).
Zwroty częściowe widać tylko w szczegółach płatności, bo Sylius nie ma dla nich stanu. Zwrot z Syliusa po częściowym
zwrocie z panelu prosi o pozostałą kwotę.

Autopay wysyła taki sam ISTN dla zwrotu zleconego z Syliusa i zrobionego w panelu, bez `MessageID`. Plugin uznaje ISTN
za dotyczący własnego zwrotu, gdy kwota i waluta pasują do nieanulowanego zwrotu zleconego z Syliusa, i wtedy odczytuje
status z API Autopay; gdy według API ten zwrot jest anulowany albo API go odrzuca, a ISTN niesie `SUCCESS`, zwrot
zostaje zapisany jako zrealizowany na podstawie podpisanego ISTN. Każdy inny zwrot plugin zapisuje jako zrobiony w
panelu. ISTN o zwrotach rozpoznaje po nieudokumentowanym prefiksie (A6 w
[docs/autopay.md](docs/autopay.md#istn-settlement-and-refund-notifications)).

Bez ISTN plugin nie widzi zwrotów z panelu: zwrot z Syliusa prosi wtedy o pełną kwotę, którą Autopay odrzuca, gdy
przekracza to, co zostało; żądanie kończy się błędem i zwrot trzeba dokończyć w panelu.

### Anulowanie

Gdy płatność Autopay zostanie anulowana w Syliusie (np. przy anulowaniu zamówienia), plugin anuluje każdą jej transakcję,
którą można jeszcze opłacić (`transactionCancel`). Jeśli Autopay zgłosi, że transakcja była już opłacona,
payment request anulowania jest oznaczany jako nieudany i logowany jest
błąd; późniejszy ITN zapisuje ostrzeżenie `payment_completed_after_failure`, a płatność nie jest kończona. Zwróć ją
w panelu Autopay. Transakcji innego serwisu Autopay (rozpoczętych przed zmianą metody) nie da się anulować bieżącymi
danymi; dostają ostrzeżenie `transaction_not_cancelled_at_autopay`.

Jeśli powiadomienie Autopay zmieniło stan płatności po jej wczytaniu (np. ITN `SUCCESS`), anulowanie kończy się
wyjątkiem `Doctrine\ORM\OptimisticLockException` (HTTP 409 w API, strona błędu w panelu administracyjnym) i nic nie
zostaje zapisane, więc np. opłacona płatność nie zostaje nadpisana jako anulowana; odśwież stronę i zdecyduj ponownie
(np. zwróć płatność). Komenda `sylius:cancel-unpaid-orders` przerywa się na tym wyjątku; część zamówień bieżącej paczki
anulowanych przed nim może być już zapisana, pozostałe (w tym zamówienie z konfliktem) nie, a następne uruchomienie je
dokończy. Przed tym uruchomieniem chroni zamówienie opłacona płatność (ITN `SUCCESS`).

## Ograniczenia

- Maszyna stanów `sylius_payment` musi używać adaptera Symfony Workflow (zob. [Wymagania](#wymagania)).
- Ponawianie ITN-ów po błędach przejściowych wymaga transportu `sync://`.
- Przy transporcie asynchronicznym ustaw `framework.router.default_uri` na publiczny adres sklepu, żeby adres powrotu
  był poprawny.
- Zwroty z panelu Autopay są synchronizowane tylko przy ISTN włączonym przez Autopay. Nie da się ich odczytać z API,
  więc plugin ufa podpisanemu ISTN w granicach opłaconej transakcji, jej waluty i kwoty płatności.
- Jedna waluta na identyfikator serwisu Autopay (jedna metoda płatności na walutę).
- Modele, w których Autopay dolicza prowizję do kwoty transakcji, nie są obsługiwane.
- Płatność, której metodę po przekierowaniu zmieniono na metodę spoza Autopay i którą potem anulowano w Syliusie,
  nie jest anulowana w Autopay; sprawdź starą transakcję w panelu Autopay.

## Założenia jeszcze niepotwierdzone w środowisku testowym Autopay

Potwierdzone w środowisku testowym Autopay 2026-12-21: rozpoczęcie transakcji, odczyt statusu transakcji, płatność
domknięta przez ITN (przez publiczny sklep), opłacenie starej transakcji po zmianie metody płatności przez klienta (A5),
`transactionCancel`, zwroty przez API ze statusem świeżo zleconego zwrotu z `outDetails/v2` oraz odrzucenie
powtórzonego `MessageID` z błędem `MESSAGE_ID_NOT_UNIQUE`. Zwrot z panelu administracyjnego, który Autopay odrzucił
(`EXTERNAL_REFUND_ERROR`, bo saldo serwisu, które nie obejmuje prowizji Autopay, było niższe niż kwota zwrotu), został
zapisany jako anulowany z błędem w logu, a płatność została `refunded`. 2026-12-22 status zwrotu zleconego przez API
został odczytany z `outDetails/v2`: w toku zaraz po zleceniu, `DONE` po 10 sekundach. Tego samego dnia w publicznym
sklepie demo zwrot z Syliusa został zapisany jako `PENDING`, a `refberg:autopay:refresh-refunds` 25 sekund później
zmienił go na `DONE`. Niepotwierdzone pozostają:

- ISTN: 2026-12-30 Autopay włączył je dla serwisu testowego. ISTN-y przychodzą na adres ITN (A3 potwierdzone) i żaden
  nie był ponawiany po odpowiedzi pluginu (A2 potwierdzone pośrednio). ISTN-y zwrotów zleconych przez API i zrobionych
  w panelu Autopay odebrała wersja 1.0.0, która ignorowała ich format; ich obsługa od 1.0.1 jest pokryta testami
  z fałszywym API wysyłającym zaobserwowany format. Nie dotarły ISTN-y rozliczeń (`SE_`) ani ze statusem `FAILURE`.
  To, że prefiks `RF_` zawsze oznacza zwrot, jest założeniem (A6).
- Nieudokumentowane nazwy błędów `WRONG_HASH` i `INVALID_SERVICE_ID` (A1). Zły klucz współdzielony lub identyfikator
  serwisu dały HTTP 403 bez nazwy błędu, co plugin traktuje jako odrzucone dane dostępowe.
- Statusy niepowodzenia z `outDetails/v2` (`CANCELED_*`) i ich mapowanie.
- Zapis anulowanego zwrotu, który Autopay jednak wykonał (zależy od ISTN).
- Anulowanej transakcji nie da się opłacić ze starego linku (opisane przez Autopay, niesprawdzone).

Wersja 1.0.0 wychodzi z tymi otwartymi punktami; ISTN jest opcjonalne (zob. [Konfiguracja](#konfiguracja)). Plugin
stosuje [Semantic Versioning](https://semver.org). Przed uruchomieniem produkcyjnym sprawdź płatności, notyfikacje,
anulowania i zwroty na własnym koncie testowym Autopay, a także ISTN, jeśli Autopay włączył je dla Twojego serwisu.

## Bezpieczeństwo

- Sekrety są przechowywane w konfiguracji bramki, którą Sylius szyfruje.
- Żądania zwrotu i anulowania działają tylko dla płatności już zwróconej lub anulowanej w Syliusie, więc nie da się ich
  wywołać przez API sklepu.
- Klucz współdzielony i hashe nie trafiają do logów ani danych payment requestów. Komunikaty wyjątków pluginu zawierają
  tylko statusy HTTP i nazwy błędów Autopay; poprzedni wyjątek może dodać błąd sieci z adresem API albo nazwę
  brakującego ustawienia.
- Payment requesty `notify` przechowują pełną treść powiadomień, w tym dane osobowe: w ITN dane płacącego, a w ISTN
  zwrotu nazwę, adres i numer rachunku odbiorcy.
- XML od Autopay jest parsowany bez dostępu do sieci, a dokumenty z DTD są odrzucane.

## Rozszerzanie i rozwój

Lista serwisów do dekorowania (ID = interfejs) oraz polecenia do testów i analizy kodu są w [README.md](README.md#extending).
Testy w środowisku testowym Autopay: `AUTOPAY_SANDBOX=1 AUTOPAY_SANDBOX_SERVICE_ID=... AUTOPAY_SANDBOX_SHARED_KEY=...
vendor/bin/phpunit --testsuite=sandbox`; scenariusze ręczne opisuje [docs/autopay.md](docs/autopay.md).

## Licencja

MIT, zob. [LICENSE](LICENSE).
