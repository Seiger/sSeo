---
sidebar_position: 2
---

# Poradnik użytkownika

[Dokumentacja sSeo](README.md) · [Poradnik dla programistów](developer-guide.md) · [Informator](reference.md)

Otwórz **Panel → Narzędzia → sSeo**. Jeśli brakuje zakładki, sprawdź uprawnienia roli i ustawienia modułu. Zrzuty ekranu pokazują wersję 1.x. W wersji 2.x układ się zmienił.

## Pulpit

Po zmianie treści sprawdź liczbę adresów URL i datę wygenerowania `sitemap.xml` dla każdej witryny. Jeśli brakuje pliku, sprawdź automatyczne generowanie i uprawnienia serwera do zapisu.

![Pulpit](../assets/images/dashboard.jpg)

## Zasoby

Otwórz dokument, produkt lub artykuł. Wybierz język, wpisz tytuł, opis i słowa kluczowe, a następnie zapisz zasób. W razie potrzeby ustaw adres kanoniczny i dyrektywę robots. Możesz też wykluczyć adres z mapy witryny lub podać priorytet i częstotliwość zmian.

Wybierz witrynę i język, a następnie sprawdź źródło HTML strony. Do testu przekierowania użyj starej ścieżki, pod którą nie ma już zasobu.

## Przekierowania

Reguły działają, gdy CMS nie znajdzie strony. Włącz przekierowania w konfiguracji. Podaj starą ścieżkę bez domeny, wybierz jedną lub wszystkie witryny i wpisz nową ścieżkę albo pełny adres HTTP(S). Wybierz `301` dla przekierowania stałego, `302` lub `307` dla tymczasowego. Zapisz regułę i sprawdź stary adres.

`old-page` → `/new-page` · `301`

![Przekierowania](../assets/images/redirects.jpg)

## robots.txt

Wybierz plik witryny i zapisz reguły dla robotów. Do indeksowania pojedynczej strony użyj jej pola robots. Jeśli ktoś zmienił plik, skopiuj swoją wersję przed odświeżeniem formularza i porównaj obie wersje. Po błędzie zapisu sprawdź każdy plik osobno.

![robots.txt](../assets/images/robots.jpg)

## Konfiguracja

W konfiguracji wpisz identyfikatory Google Tag Manager i Google Analytics 4 w odpowiednich polach, oddzielając je przecinkami. Nieużywane pola pozostaw puste. Wybierz parametry zapytania, które mają włączać `noindex`.

- Google Tag Manager — `GTM-AAAAAAA`
- Google Analytics 4 — `G-XXXXXXXXXX`

Wybierz, czy zastąpić istniejące metatagi, czy dodać tylko brakujące. Możesz też włączyć generowanie mapy witryny, wybrać atrybuty produktów sCommerce dla szablonów i ustawić dodawanie lub usuwanie `www.`.

![Konfiguracja](../assets/images/configure.jpg)

## Szablony metadanych (PRO)

Ustaw domyślny tytuł, opis i słowa kluczowe. Zmień je dla poszczególnych stron w polach SEO. W razie konfliktu skopiuj swoje zmiany, odśwież formularz i porównaj wartości.

`[*pagetitle*] — [(site_name)]`

![Szablony metadanych](../assets/images/templates.png)

## sMultisite

Podaj osobne identyfikatory analityki dla każdej witryny sMultisite. Jeśli witryna nie ma własnego pliku `robots.txt`, sprawdź plik w katalogu głównym. Przed edycją sprawdź wybór witryny.
