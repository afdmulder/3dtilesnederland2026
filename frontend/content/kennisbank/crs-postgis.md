---
title: Coördinatenstelsels en PostGIS
description: Controleer de ligging van je gegevens voordat je 3D Tiles genereert.
category: Data voorbereiden
order: 21
featured: false
---
## Waarom CRS belangrijk is

Een correct coördinatenstelsel zorgt dat modellen op de juiste plek terechtkomen. Leg het bron-CRS en het gewenste doel-CRS expliciet vast.

## Controleer de registratie

Met PostGIS kun je het geregistreerde SRID van geometrieën opvragen. Vervang onderstaande tabel- en kolomnamen door die van je eigen database.

```sql
SELECT ST_SRID(geom) AS srid, COUNT(*)
FROM gebouwen
GROUP BY ST_SRID(geom);
```

Een geregistreerd SRID bewijst niet automatisch dat de coördinaten inhoudelijk correct zijn. Vergelijk bekende punten met een betrouwbare referentie voordat je transformeert.

## Hoogtegegevens

Controleer ook de verticale referentie en eenheden. Vermeng geen hoogtes uit verschillende referenties zonder een vastgelegde conversie.
