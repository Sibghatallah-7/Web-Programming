FROM php:8.3-apache-bookworm

ENV DEBIAN_FRONTEND=noninteractive \
    DOCUMENT_CONVERTER_PYTHON=/opt/converter-venv/bin/python \
    DOCUMENT_CONVERTER_OFFICE=soffice \
    DOCUMENT_CONVERTER_HELPER=/opt/document-converter/convert_documents.py

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        curl \
        fontconfig \
        fonts-liberation \
        libreoffice-impress \
        libreoffice-writer \
        python3 \
        python3-venv \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod headers

WORKDIR /opt/document-converter
COPY requirements.txt ./requirements.txt
RUN python3 -m venv /opt/converter-venv \
    && /opt/converter-venv/bin/pip install --no-cache-dir --upgrade pip \
    && /opt/converter-venv/bin/pip install --no-cache-dir -r requirements.txt

COPY convert_documents.py ./convert_documents.py
COPY week_10.php /var/www/html/index.php
COPY docker/apache.conf /etc/apache2/conf-enabled/zz-document-converter.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/document-converter.ini

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD curl --fail --silent http://127.0.0.1/ > /dev/null || exit 1
