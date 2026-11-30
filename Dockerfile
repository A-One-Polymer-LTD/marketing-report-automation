# Marketing Email Automation — weekly report email, as its own service.
#
# The marketing app lives in the "marketing" project on Dokploy. This
# project is ONLY the weekly report email: a PHP CLI image that runs
# app/cron/weekly-report.php on a schedule, reads the same marketing
# database, and sends the Sunday report. No web server, no sessions.
FROM php:8.4-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends cron libicu-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip \
 && rm -rf /var/lib/apt/lists/*

COPY docker/crontab /etc/cron.d/report
RUN chmod 0644 /etc/cron.d/report

COPY docker/entrypoint.sh /usr/local/bin/marketing-report-entrypoint
# Files edited on Windows get CRLF line endings, which break shell scripts.
RUN sed -i 's/\r$//' /usr/local/bin/marketing-report-entrypoint \
 && chmod +x /usr/local/bin/marketing-report-entrypoint

WORKDIR /app
COPY --chown=www-data:www-data app ./app
COPY --chown=www-data:www-data storage ./storage
COPY --chown=www-data:www-data logs ./logs

ENTRYPOINT ["marketing-report-entrypoint"]
CMD ["cron", "-f"]
