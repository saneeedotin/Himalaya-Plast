FROM php:8.3-apache-bookworm
WORKDIR /var/www/html
RUN apt-get update && apt-get install -y --no-install-recommends python3-venv libgl1 libglib2.0-0 libgomp1 \
    && rm -rf /var/lib/apt/lists/* && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php=Off\npost_max_size=10M\nupload_max_filesize=2M\n' > "$PHP_INI_DIR/conf.d/hpos.ini"
COPY hpos-php/tools/po-requirements.txt tools/
RUN python3 -m venv /opt/reader && /opt/reader/bin/pip install --no-cache-dir -r tools/po-requirements.txt \
    && /opt/reader/bin/python -c 'import rapidocr_onnxruntime, PIL, pypdfium2'
COPY hpos-php/app/ app/
COPY hpos-php/public/ public/
COPY hpos-php/tools/cron.php hpos-php/tools/setup.php hpos-php/tools/read_po.py tools/
COPY deploy/railway.php config/config.php
COPY deploy/start.sh /usr/local/bin/hpos-start
RUN sed -i 's/\r$//' /usr/local/bin/hpos-start
CMD ["sh", "/usr/local/bin/hpos-start"]
