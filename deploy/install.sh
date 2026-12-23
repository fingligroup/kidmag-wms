#!/usr/bin/env bash
set -Eeuo pipefail
umask 022

fail() { printf '%s\n' "$*" >&2; exit 1; }
is_tag() { [[ $1 =~ ^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]; }

mode=install
if [[ ${1:-} == --cron ]]; then
    mode=cron
    shift
fi

[[ $# == 1 && $mode == cron || $# == 3 && $mode == install ]] ||
    fail 'Использование: bash deploy/install.sh /путь/к/сайту GIT_URL v1.2.3'
[[ $EUID != 0 ]] || fail 'Запустите установщик от пользователя сайта ISPmanager.'
[[ $1 == /* && -d $1 ]] || fail 'Укажите абсолютный путь к существующему корню сайта ISPmanager.'
root=$(cd "$1" && pwd -P)
[[ $root != / ]] || fail 'Укажите каталог сайта.'
shared="$root/shared"
state="$shared/storage/app/deployment"
repository="$shared/repository.git"
current="$root/current"

if [[ $mode == install ]]; then
    [[ $2 == https://* || $2 == ssh://* || $2 == git@*:* ]] ||
        fail 'Укажите HTTPS- или SSH-адрес Git.'
    is_tag "$3" || fail 'Нужен тег формата v1.2.3.'
    [[ ! -e $current && ! -L $current ]] || fail 'Сайт уже установлен или каталог current занят.'
    install -d -m 700 "$shared" "$shared/backups" "$state" \
        "$shared/storage/app/private" "$shared/storage/app/public" "$shared/storage/logs" \
        "$shared/storage/framework/cache/data" "$shared/storage/framework/sessions" "$shared/storage/framework/views"
    mkdir -p "$root/releases"
    touch "$state/lock" "$state/traffic.lock"
    if [[ ! -f $shared/.env ]]; then
        install -m 600 "$(dirname "$0")/production.env.example" "$shared/.env"
        printf 'Заполните %s и снова запустите ту же команду.\n' "$shared/.env"
        exit
    fi
else
    [[ -L $current && -f $shared/tools ]] || fail 'WMS ещё не установлена.'
    # This file is written by the installer and lives outside the public directory.
    source "$shared/tools"
    touch "$state/heartbeat"
fi

exec 9<>"$state/lock"
if ! flock -xn 9; then
    [[ $mode == cron ]] && exit 0
    fail 'Установка или обновление уже запущены.'
fi

write_status() {
    printf '%s\n' "$1" > "$state/status.tmp"
    mv -fT "$state/status.tmp" "$state/status"
}

if [[ $mode == cron ]]; then
    if [[ -f $state/status && $(<"$state/status") == running ]]; then
        rm -f -- "$state/request"
        printf '%s Обновление было прервано. Проверьте релиз, базу и режим обслуживания.\n' "$(date -Is)" >> "$state/update.log"
        write_status failed
        exit 1
    fi
    if [[ ! -f $state/request ]]; then
        if [[ ! -f $shared/storage/framework/down ]]; then
            cd "$current"
            "$php_bin" artisan schedule:run --no-interaction
        fi
        exit
    fi
    exec >>"$state/update.log" 2>&1
    printf '\n%s Начато обновление.\n' "$(date -Is)"
    write_status running
    rm -f -- "$state/request"
else
    php_bin=$(command -v "${PHP_BIN:-php}") || fail 'Укажите путь к CLI PHP через PHP_BIN.'
    composer_bin=${COMPOSER_BIN:-composer}
    if [[ $composer_bin != /* ]]; then
        composer_bin=$(command -v "$composer_bin") || fail 'Укажите путь к Composer через COMPOSER_BIN.'
    fi
    [[ -r $composer_bin ]] || fail 'Не удалось прочитать файл Composer.'
    dump_bin=$(command -v mariadb-dump || command -v mysqldump) || fail 'Установите клиент mariadb-dump или mysqldump.'
    command -v npm >/dev/null || fail 'Установите Node.js 22+ с npm.'
    node -e 'process.exit(Number(process.versions.node.split(".")[0]) < 22 ? 1 : 0)' ||
        fail 'Требуется Node.js 22 или новее.'
    (
        umask 077
        printf 'export PATH=%q\nphp_bin=%q\ncomposer_bin=%q\ndump_bin=%q\n' "$PATH" "$php_bin" "$composer_bin" "$dump_bin" > "$shared/tools"
    )
    if [[ ! -d $repository ]]; then
        git init --bare "$repository"
    fi
    git --git-dir="$repository" config remote.origin.url "$2"
fi

stage=
backup_tmp=
in_maintenance=0
migration_started=0

finish() {
    local result=$?
    if [[ -n $backup_tmp ]]; then
        rm -f -- "$backup_tmp"
    fi
    if [[ $result != 0 ]]; then
        if (( in_maintenance && ! migration_started )); then
            (cd "$current" && "$php_bin" artisan up) || true
        fi
        if [[ -n $stage ]] && (( ! migration_started )); then
            rm -rf -- "$stage"
        fi
        if [[ $mode == cron ]]; then
            printf '%s Ошибка обновления (код %s).\n' "$(date -Is)" "$result"
            write_status failed
        fi
    fi
}
trap finish EXIT

export GIT_TERMINAL_PROMPT=0
export GIT_SSH_COMMAND="${GIT_SSH_COMMAND:-ssh -o BatchMode=yes -o StrictHostKeyChecking=yes}"
git_repo=(git --git-dir="$repository")
"${git_repo[@]}" fetch --no-tags origin 'refs/tags/v*:refs/tags/v*'

if [[ $mode == install ]]; then
    tag=$3
else
    [[ ! -f $shared/storage/framework/down ]] || fail 'WMS уже в режиме обслуживания.'
    installed=$(<"$current/RELEASE")
    is_tag "$installed" || fail 'Не удалось определить установленный тег.'
    tag=
    for candidate in $("${git_repo[@]}" tag --list 'v*' --sort=-version:refname); do
        if is_tag "$candidate"; then
            tag=$candidate
            break
        fi
    done
    [[ -n $tag ]] || fail 'В Git отсутствуют релизные теги.'
    if [[ $tag == "$installed" ]]; then
        write_status current
        exit
    fi
    [[ $(printf '%s\n' "$installed" "$tag" | sort -V | tail -n 1) == "$tag" ]] ||
        fail 'Последний тег старше установленной версии.'
    "${git_repo[@]}" merge-base --is-ancestor "refs/tags/$installed^{commit}" "refs/tags/$tag^{commit}" ||
        fail 'Новый релиз не продолжает историю установленного.'
fi

printf 'Подготовка %s\n' "$tag"
stage=$(mktemp -d "$root/releases/$tag.XXXXXXXX")
chmod 755 "$stage"
"${git_repo[@]}" archive "refs/tags/$tag^{commit}" | tar -xf - -C "$stage"
cd "$stage"
[[ -d storage && ! -L storage && ! -e .env && ! -L .env ]] || fail 'Неверная структура релиза.'
mv storage .storage-template
ln -s "$shared/storage" storage
ln -s "$shared/.env" .env
printf '%s\n' "$tag" > RELEASE
composer=("$composer_bin")
if [[ $composer_bin == *.phar || $(head -c 5 "$composer_bin") == '<?php' || $(head -n 1 "$composer_bin") == '#!'*php* ]]; then
    composer=("$php_bin" "$composer_bin")
fi
"${composer[@]}" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
[[ -s vendor/autoload.php ]] || fail 'Composer не установил зависимости PHP.'
npm ci --include=dev --no-audit --no-fund
npm run build
[[ -s public/build/manifest.json ]] || fail 'Не найдена сборка Vite.'
rm -rf -- node_modules .storage-template
"$php_bin" artisan route:list --path=wms/deployment

if [[ $mode == install ]]; then
    "$php_bin" deploy/database.php check-install
    read -r -p 'Email менеджера WMS: ' manager_email
    read -r -s -p 'Пароль менеджера WMS (12–72 байта): ' manager_password
    printf '\n'
    [[ $manager_email =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] || fail 'Проверьте email.'
    export LC_ALL=C
    [[ ${#manager_password} -ge 12 && ${#manager_password} -le 72 && $manager_password != local-manager-2026 ]] ||
        fail 'Введите отдельный пароль длиной от 12 до 72 байт.'
    unset LC_ALL
    if grep -qE '^APP_KEY=[[:space:]]*$' .env; then
        "$php_bin" artisan key:generate --force
    fi
else
    in_maintenance=1
    (cd "$current" && "$php_bin" artisan down --retry=60)
    [[ -f $shared/storage/framework/down ]] || fail 'Не удалось включить режим обслуживания.'
    exec 8<>"$state/traffic.lock"
    deadline=$((SECONDS + 120))
    until flock -xn 8; do
        (( SECONDS < deadline )) || fail 'Активные запросы WMS не завершились за две минуты.'
        sleep 1
    done
    backup=$(mktemp "$shared/backups/$installed-$(date +%Y%m%d-%H%M%S)-XXXXXXXX.sql.tmp")
    backup_tmp=$backup
    (cd "$current" && "$php_bin" deploy/database.php backup "$dump_bin" "$shared/backups") > "$backup_tmp"
    [[ -s $backup_tmp ]] || fail 'Резервная копия пуста.'
    mv -T "$backup_tmp" "${backup_tmp%.tmp}"
    backup_tmp=
    printf 'Резервная копия: %s\n' "${backup%.tmp}"
fi

migration_started=1
"$php_bin" artisan migrate --force --no-interaction
if [[ $mode == install ]]; then
    WMS_MANAGER_EMAIL="$manager_email" WMS_MANAGER_PASSWORD="$manager_password" "$php_bin" artisan db:seed --force --no-interaction
    unset manager_password
else
    ln -sfnT -- "$(readlink "$current")" "$root/previous"
fi

ln -sT -- "releases/${stage##*/}" "$stage/current-link"
mv -Tf -- "$stage/current-link" "$current"
if [[ $mode == cron ]]; then
    "$php_bin" artisan up
    [[ ! -f $shared/storage/framework/down ]] || fail 'Не удалось выключить режим обслуживания.'
    write_status updated
else
    write_status idle
    printf 'Установлена версия %s. Публичный каталог сайта: /current/public\n' "$tag"
    printf 'Команда задания ISPmanager на каждую минуту:\n/bin/bash %q --cron %q\n' "$current/deploy/install.sh" "$root"
fi
