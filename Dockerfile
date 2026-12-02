FROM php:8.3-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql gd \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY src ./src
COPY views ./views
COPY public ./public
COPY database ./database
COPY bin ./bin
COPY examples ./examples
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
