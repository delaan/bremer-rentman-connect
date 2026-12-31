# Bremer Rentman Connect

Dit pakket is bedoeld voor de beheerder van de updatebron. Installeer in WordPress uitsluitend de afzonderlijke plugin-ZIP.

1. Maak een eigen **openbare** GitHub-repository voor deze plugin. De code en de pakketten zijn voor iedereen leesbaar. Controleer of dat gewenst is. Publiceer nooit API-sleutels, wachtwoorden, klantgegevens of een kopie van WordPress. Beperk schrijftoegang, gebruik tweestapsverificatie en bescherm de hoofdbranch.
2. Schakel in Settings → General → Releases de optie Enable release immutability in vóór de eerste publicatie.
3. Pak het bronpakket uit en zet de inhoud in de hoofdmap van de repository, inclusief de verborgen map .github. Controleer dat .github/workflows/release.yml en bremer-rentman/bremer-rentman.php in GitHub staan.
4. Start Actions → Bremer release voorbereiden → Run workflow op de standaardbranch. De workflow heeft schrijfrechten voor releases nodig. Controleer de conceptrelease v1.1.0, de notities en het bestand bremer-rentman.zip. Publiceer de release pas na controle. Dit legt de basisversie voor herstel vast.
5. Ga in WordPress naar Rentman → Pluginupdates. Koppel eigenaar/repository. Controleer de status. Gebruik één WordPress-site, geen multisite. De PHP-extensie ZipArchive en uitgaande HTTPS-toegang tot GitHub inclusief downloads zijn vereist.
6. Pas bij volgende versies de broncode, de Version-regel in het hoofdbestand en RELEASE.md aan. Test eerst op de testsite. Start de workflow opnieuw en publiceer de gecontroleerde conceptrelease. De versie moet hoger zijn. Gebruik voor tests een aparte repository of handmatige ZIP-installatie. De workflow zelf is niet op GitHub uitgevoerd.
7. WordPress controleert tijdens de reguliere updatecontroles. Gebruik Controleer op updates om de cache te verversen. Automatische installatie is optioneel via Plugins. Deze versie gebruikt de standaard WordPress-updater. De plugin moet actief zijn. Koppel alleen je eigen vertrouwde repository. De hash komt van GitHub, er is geen onafhankelijke handtekening van de auteur.
8. Maak een volledige back-up vóór updates. Herstellen kan met directe schrijfrechten naar een eerdere onveranderbare versie in de laatste 30 releases vanaf 1.1.0. Dit zet alleen bestanden terug. Na herstel pauzeert de plugin automatische updates tot je deze hervat. Bij een kapotte beheeromgeving herstel je de back-up via de hosting.
