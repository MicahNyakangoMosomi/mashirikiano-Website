# Akiba interest EOD

Akiba interest is configured as an **annual percentage rate** in Admin → Settings. The daily EOD job applies `annual rate / 365` to each member's net Akiba contribution balance plus previously posted interest, rounding each daily posting to cents. A changed rate is read by every EOD run and affects calculations from that day onward; posted history is retained at the rate used when it was calculated.

Apply `database/akiba_interest_migration.sql` on an existing database, then configure the rate in Settings. The service also creates/updates the required schema when settings, dashboard, or EOD pages are opened.

Run the EOD command once every night, after contributions and withdrawals for the day have settled:

```text
php /path/to/mashirikiano-Website/bin/eod_akiba_interest.php
```

Example Linux crontab entry for 23:55 East Africa Time (configure the server timezone accordingly):

```cron
55 23 * * * cd /path/to/mashirikiano-Website && /usr/bin/php bin/eod_akiba_interest.php >> logs/eod_akiba_interest.log 2>&1
```

The unique `(MemberID, CalculationDate)` ledger key and per-member database transaction make reruns safe. Each posting records its calculation date, opening principal, annual rate, interest amount, closing interest, and closing total balance; the account row stores its cumulative interest and last calculated date. Missed dates are caught up once each using the rate configured when the catch-up runs. Use a single scheduler instance to avoid concurrent EOD jobs.
