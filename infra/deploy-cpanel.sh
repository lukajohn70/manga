#!/usr/bin/env bash
set -e

# ==============================================================================
# MANGA MARKETPLACE — cPanel Git Deployment Handler (Laravel PHP + Static Storefront)
# Domain: manga.jlm.com.ng
# ==============================================================================

echo "--- Starting cPanel Deployment for manga.jlm.com.ng (PHP/Laravel + Static) ---"

# Detect target deployment path
if [ -n "$DEPLOYPATH" ] && [ -d "$DEPLOYPATH" ]; then
  TARGET="$DEPLOYPATH"
elif [ -d "$HOME/manga.jlm.com.ng" ]; then
  TARGET="$HOME/manga.jlm.com.ng"
elif [ -d "$HOME/public_html/manga.jlm.com.ng" ]; then
  TARGET="$HOME/public_html/manga.jlm.com.ng"
elif [ -d "$HOME/public_html" ]; then
  TARGET="$HOME/public_html"
else
  TARGET="$HOME/manga.jlm.com.ng"
  mkdir -p "$TARGET"
fi

echo "Deployment target directory: $TARGET"
TARGET="${TARGET%/}"

# 1. Sync static storefront build (apps/web-store/out) to document root
if [ -d "apps/web-store/out" ]; then
  echo "Synchronizing static storefront files..."
  if command -v rsync &> /dev/null; then
    rsync -av --delete \
      --exclude='.env' \
      --exclude='.env.*' \
      --exclude='.cpanel.yml' \
      --exclude='.htaccess' \
      --exclude='.user.ini' \
      --exclude='php.ini' \
      --exclude='.ftpquota' \
      --exclude='.well-known' \
      --exclude='cgi-bin' \
      --exclude='laravel-api' \
      --exclude='uploads' \
      --exclude='node_modules' \
      --exclude='tmp' \
      --exclude='error_log' \
      --exclude='*.log' \
      ./apps/web-store/out/ "$TARGET/"
  else
    /bin/cp -rf apps/web-store/out/* "$TARGET/" 2>/dev/null || true
  fi
fi

# 2. Deploy Apache / LiteSpeed .htaccess rules
/bin/cp -f .htaccess "$TARGET/.htaccess" 2>/dev/null || true

# 3. Sync Laravel PHP backend to $TARGET/laravel-api
echo "Synchronizing Laravel PHP backend..."
mkdir -p "$TARGET/laravel-api"
if command -v rsync &> /dev/null; then
  rsync -av --delete \
    --exclude='.env' \
    --exclude='.env.*' \
    --exclude='.composer.lock.sha256' \
    --exclude='.git' \
    --exclude='tests' \
    --exclude='vendor' \
    --exclude='node_modules' \
    --exclude='database/database.sqlite' \
    --exclude='storage/app/.laravel_app_key' \
    --exclude='storage/app/.manga_session_secret' \
    --exclude='storage/logs/*' \
    --exclude='storage/framework/cache/data/*' \
    --exclude='storage/framework/sessions/*' \
    --exclude='storage/framework/views/*' \
    ./apps/laravel-api/ "$TARGET/laravel-api/"
else
  /bin/cp -rf apps/laravel-api/* "$TARGET/laravel-api/" 2>/dev/null || true
fi

mkdir -p \
  "$TARGET/laravel-api/storage/app/public" \
  "$TARGET/laravel-api/storage/framework/cache/data" \
  "$TARGET/laravel-api/storage/framework/sessions" \
  "$TARGET/laravel-api/storage/framework/views" \
  "$TARGET/laravel-api/storage/logs" \
  "$TARGET/laravel-api/bootstrap/cache"

chmod -R 755 "$TARGET/laravel-api/storage" "$TARGET/laravel-api/bootstrap/cache" 2>/dev/null || true

# Detect PHP CLI binary for Composer & Artisan cache clearing
PHP_BIN=""
for candidate in \
  /opt/cpanel/ea-php83/root/usr/bin/php \
  /opt/cpanel/ea-php82/root/usr/bin/php \
  /opt/cpanel/ea-php84/root/usr/bin/php \
  /usr/local/bin/php \
  "$(command -v php 2>/dev/null || true)"; do
  if [ -n "$candidate" ] && [ -x "$candidate" ]; then
    PHP_BIN="$candidate"
    break
  fi
done

# 4. Install / update Laravel Composer dependencies if composer.lock changed or vendor is missing
LOCK_HASH_FILE="$TARGET/laravel-api/.composer.lock.sha256"
NEW_LOCK_HASH=$(sha256sum apps/laravel-api/composer.lock 2>/dev/null | awk '{print $1}' || echo "")
OLD_LOCK_HASH=$(cat "$LOCK_HASH_FILE" 2>/dev/null || echo "")

if [ ! -f "$TARGET/laravel-api/vendor/autoload.php" ] || [ "$NEW_LOCK_HASH" != "$OLD_LOCK_HASH" ]; then
  echo "Installing Laravel Composer dependencies..."

  COMPOSER_BIN=""
  for cbin in \
    "$(command -v composer 2>/dev/null || true)" \
    /opt/cpanel/composer/bin/composer \
    /usr/local/bin/composer; do
    if [ -n "$cbin" ] && [ -x "$cbin" ]; then
      COMPOSER_BIN="$cbin"
      break
    fi
  done

  if [ -n "$PHP_BIN" ]; then
    export PATH="$(dirname "$PHP_BIN"):$PATH"
    export COMPOSER_MEMORY_LIMIT=-1
    export COMPOSER_ALLOW_SUPERUSER=1
    INSTALLED=0
    if [ -n "$COMPOSER_BIN" ]; then
      if (cd "$TARGET/laravel-api" && "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction); then
        INSTALLED=1
      fi
    fi
    if [ "$INSTALLED" -eq 0 ]; then
      if [ ! -f /tmp/composer.phar ]; then
        "$PHP_BIN" -r "copy('https://getcomposer.org/composer-stable.phar', '/tmp/composer.phar');" 2>/dev/null \
          || curl -fsSL https://getcomposer.org/composer-stable.phar -o /tmp/composer.phar 2>/dev/null \
          || true
      fi
      if [ -f /tmp/composer.phar ]; then
        (cd "$TARGET/laravel-api" && "$PHP_BIN" /tmp/composer.phar install --no-dev --optimize-autoloader --no-interaction) || true
      fi
    fi
    if [ -f "$TARGET/laravel-api/vendor/autoload.php" ] && [ -n "$NEW_LOCK_HASH" ]; then
      echo "$NEW_LOCK_HASH" > "$LOCK_HASH_FILE"
    fi
  else
    echo "Warning: PHP CLI binary not found; skipped Composer install."
  fi
fi

# Clear stale Laravel bootstrap/route/view caches so new deployments apply immediately
rm -f "$TARGET/laravel-api/bootstrap/cache/config.php" \
      "$TARGET/laravel-api/bootstrap/cache/routes-v7.php" \
      "$TARGET/laravel-api/bootstrap/cache/services.php" \
      "$TARGET/laravel-api/bootstrap/cache/packages.php" 2>/dev/null || true
if [ -n "${PHP_BIN:-}" ] && [ -f "$TARGET/laravel-api/vendor/autoload.php" ]; then
  (cd "$TARGET/laravel-api" && "$PHP_BIN" artisan config:clear >/dev/null 2>&1 || true)
  (cd "$TARGET/laravel-api" && "$PHP_BIN" artisan route:clear >/dev/null 2>&1 || true)
  (cd "$TARGET/laravel-api" && "$PHP_BIN" artisan view:clear >/dev/null 2>&1 || true)
fi

# 5. Ensure .env exists if .env.example is present
if [ ! -f "$TARGET/.env" ] && [ -f ".env.example" ]; then
  echo "Creating initial .env from .env.example..."
  cp .env.example "$TARGET/.env"
fi

# 6. Maintain clean git working tree for cPanel Git Version Control
git config core.fileMode false 2>/dev/null || true
git reset --hard HEAD 2>/dev/null || true

echo "✅ Deployment finished successfully for manga.jlm.com.ng"
exit 0
