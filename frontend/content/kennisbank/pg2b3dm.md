---
title: Gebouwen genereren met pg2b3dm
description: Van ruimtelijke gegevens in PostGIS naar een gebouwentileset.
category: Zelf tilesets genereren
order: 10
featured: true
source: https://3dtilesnederland.nl/zelf-maken-pg2b3dm/
---
## Benodigde software

- PostgreSQL met de PostGIS-extensie
- Een hulpmiddel voor import en controle van ruimtelijke data, zoals GDAL of QGIS
- pg2b3dm

Controleer de onderlinge compatibiliteit en de documentatie van de door jou geïnstalleerde versies.

## Database voorbereiden

Maak een eigen testdatabase aan. Als PostGIS op de databaseserver is geïnstalleerd en je de benodigde rechten hebt, activeer je de extensie in die database:

```sql
CREATE EXTENSION IF NOT EXISTS postgis;
```

Importeer een beperkt aantal gebouwen. Controleer geometrie, identificatie en bron-CRS voordat je gaat genereren.

## Tileset genereren

De generator leest de voorbereide geometrie uit de ruimtelijke database. Begin met een beperkte selectie, controleer de generatoropties voor jouw versie en schrijf de uitvoer naar een aparte map.

## Resultaat controleren

- Staat de geometrie op de juiste plek?
- Kloppen relatieve hoogtes en schaal?
- Laadt de tileset in je eigen viewer?
- Zijn de gebruikte data en versies gedocumenteerd?

De versie-specifieke commando's, voorbeelddata en screenshots van de bestaande handleiding volgen bij de inhoudelijke migratie.
