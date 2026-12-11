# The weekly edition as a one-shot container: build, deliver, exit.
# php:cli-alpine already ships curl, dom, simplexml, mbstring and iconv; bash is
# for bin/weekly.
FROM php:8.4-cli-alpine
RUN apk add --no-cache bash
WORKDIR /app
COPY bin ./bin
COPY src ./src
ENV IODE_NEWS_ENV=/run/issacar/news.env \
    IODE_NEWS_ARCHIVE=/data/editions
ENTRYPOINT ["bin/weekly"]
