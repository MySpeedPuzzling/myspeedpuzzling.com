# Puzzled 2026 art

`geometry.json` is the jigsaw geometry of Puzzled 2026 for the Python emblem build: the single-piece icon, a 2x1 pair
that fits together (the left piece carries the tab), a 2x2 grid with its cut lines, and the single piece sampled into a
polygon. It is generated from `src/Services/Puzzled/JigsawGeometry.php`, the only source of piece shapes, by
`tests/Services/Puzzled/JigsawGeometryExportTest.php` (which also fails when the file is stale) - never edit it by hand
and never draw a piece another way; after a change of the geometry run
`UPDATE_PUZZLED_GEOMETRY=1 vendor/bin/phpunit tests/Services/Puzzled/JigsawGeometryExportTest.php`.
