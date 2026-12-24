# Recorded Search Console export

`recorded-en.csv` is the Pages table of a real export, made on 2026-12-24 from a property we own: Performance → Search results, "Compare last 28 days to previous period", Export → Download CSV, interface in English. In the ZIP the file is called `Pages.csv`, beside `Queries.csv`, `Countries.csv`, `Devices.csv`, `Filters.csv` and `Search appearance.csv`.

**Kept from the real file:** the heading line, the column order, the separators, no byte-order mark, line ends (LF), no quotes, no line end after the last line, and `0` for a page with nothing in one of the periods.

**Replaced:** every page address (by `{home}` and the `basic` set's paths) and every number (by the `basic` set's current and previous values), so nothing of the real site is left. The property had no clicks, so a CTR other than `0%` was not seen: those cells are written by us. CTR isn't read.

A second export in another interface language is still to be recorded, to confirm the decimal separator.
