FROM node:22-alpine AS builder

WORKDIR /app

RUN corepack enable && corepack prepare pnpm@latest --activate

COPY package.json pnpm-lock.yaml pnpm-workspace.yaml turbo.json tsconfig.base.json ./
COPY packages/ ./packages/
COPY apps/web-store/ ./apps/web-store/

RUN pnpm install --frozen-lockfile
RUN pnpm --filter @manga/web-store build

# ==============================================================================
# Static Frontend Runtime
# ==============================================================================
FROM nginx:alpine AS runner

COPY --from=builder /app/apps/web-store/out /usr/share/nginx/html

EXPOSE 80
