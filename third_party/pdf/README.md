# Offline PDF import dependencies

Only locally generated application PDFs are accepted. There is no PDF upload or remote URL input.

- FPDI v2.6.10, Setasign/FPDI, commit be29a9d43c64f06569c1075f181e43d829a3d5bb; src/ (FPDF adapter), LICENSE.txt retained. MIT.
- FPDF 1.9.0, Setasign/FPDF, commit 051b70e4c57dedc88df41b1eff1c62894e5f9ed0; fpdf.php, font/, license.txt retained. Permissive FPDF license.

Sources are unmodified and their Git blob SHA-1 was verified against the pinned official repository tree. Vendored explicitly so read-only, offline manual demos can import PDFs without Composer or a new runtime executable. Update from the official repositories and retain licenses when upgrading.

https://manuals.setasign.com/fpdi-manual/v2/installation/
