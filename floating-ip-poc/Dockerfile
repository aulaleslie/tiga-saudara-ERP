FROM alpine:3.22

RUN apk add --no-cache bash curl iproute2 keepalived nginx

COPY entrypoint.sh /entrypoint.sh
COPY configs/ /etc/keepalived/poc/

ENTRYPOINT ["bash", "/entrypoint.sh"]
