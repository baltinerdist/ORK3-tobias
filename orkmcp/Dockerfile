# The hosted MCP server. Build from the repository root: the API document is outside this folder.
#   docker build -f orkmcp/Dockerfile -t ork-mcp .
FROM node:22-slim AS build
WORKDIR /src/orkmcp
COPY orkmcp/package.json orkmcp/package-lock.json ./
RUN npm ci --ignore-scripts
COPY orkservice/Api/spec/openapi.v2.json /src/orkservice/Api/spec/openapi.v2.json
COPY orkmcp/tsconfig.json orkmcp/tsconfig.build.json ./
COPY orkmcp/scripts scripts
COPY orkmcp/src src
RUN npm run build && npm prune --omit=dev --ignore-scripts

FROM node:22-slim
ENV NODE_ENV=production
WORKDIR /app
COPY --from=build /src/orkmcp/package.json ./
COPY --from=build /src/orkmcp/node_modules node_modules
COPY --from=build /src/orkmcp/build build
RUN install -d -o node -g node -m 700 /data
VOLUME /data
USER node
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s CMD ["node", "-e", "fetch('http://127.0.0.1:8080/healthz').then(r => process.exit(r.ok ? 0 : 1), () => process.exit(1))"]
CMD ["node", "build/hosted/index.js"]
