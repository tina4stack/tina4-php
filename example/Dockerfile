FROM tina4stack/tina4-php:v3

WORKDIR /app
COPY composer.json ./
RUN composer install --no-dev --optimize-autoloader
COPY . .
RUN mkdir -p data src/public/uploads

EXPOSE 7145
# Liveness (ADR-0046): the PHP already in the image GETs /health over loopback,
# no curl or wget needed. Anything but a 2xx, or no answer within 2.5s, is
# unhealthy. Kubernetes ignores this and uses its own probes (/health, /ready).
HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 CMD ["php", "-r", "$s=@fsockopen('127.0.0.1',7145,$e,$m,1);if(!$s){exit(1);}stream_set_timeout($s,1,500000);fwrite($s,\"GET /health HTTP/1.0\\r\\nHost: 127.0.0.1\\r\\nConnection: close\\r\\n\\r\\n\");exit(preg_match('#^HTTP/\\S+ 2\\d\\d #',(string)fgets($s))?0:1);"]
CMD ["php", "index.php"]
