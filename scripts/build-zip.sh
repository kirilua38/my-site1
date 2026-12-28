#!/usr/bin/env bash
# Собирает архив сайта для выкладки на хостинг: dist/site.zip.
# Файлы берутся из последнего коммита (git archive), а не из рабочей папки:
# незакоммиченные правки и файлы вне git (private/ с токеном) в архив не попадут.
# В архив идёт только белый список ниже, служебное (.git, docs, scripts, .claude, data/photo) на сервер не уходит.
# Запуск из корня проекта в Git Bash: bash scripts/build-zip.sh
set -euo pipefail

cd "$(dirname "$0")/.."

# Белый список: всё, что нужно сайту на хостинге
FILES=(
  .htaccess
  index.html
  kod95ukr.html
  chipcard.html
  contacts.html
  faq.html
  css
  js
  img
  vendor
  api
  server
  data/ukraine.geo.json
)

# Правки, которых нет в коммите, на сервер не уйдут: предупреждаем
if [ -n "$(git status --porcelain -- "${FILES[@]}")" ]; then
  echo "Внимание: в файлах сайта есть незакоммиченные правки, в архив они не попадут." >&2
fi

mkdir -p dist
rm -f dist/site.zip
git archive --format=zip --output=dist/site.zip HEAD "${FILES[@]}"

echo "Готово: dist/site.zip ($(du -h dist/site.zip | cut -f1)), коммит $(git rev-parse --short HEAD)"
