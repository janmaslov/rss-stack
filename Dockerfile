FROM docker.io/library/composer:2 AS build
WORKDIR /src
COPY xExtension-RssCuration/composer.json xExtension-RssCuration/composer.lock xExtension-RssCuration/
RUN composer install --working-dir=xExtension-RssCuration --no-dev --no-plugins --no-scripts --prefer-dist --no-interaction
COPY classifier-fork/ classifier-fork/
RUN bash classifier-fork/build.sh --output /out/xExtension-LlmClassification

FROM docker.io/freshrss/freshrss:1.31.0
COPY --from=build /out/xExtension-LlmClassification/ /var/www/FreshRSS/extensions/xExtension-LlmClassification/
COPY xExtension-RssCuration/ /var/www/FreshRSS/extensions/xExtension-RssCuration/
COPY --from=build /src/xExtension-RssCuration/vendor/ /var/www/FreshRSS/extensions/xExtension-RssCuration/vendor/
COPY decision-adapter/apache.conf /etc/apache2/conf-enabled/rss-curation.conf
COPY decision-adapter/decision.php /opt/rss-curation/v1/chat/completions
COPY install/configure-reader.php install/starting-prompt.txt /opt/
