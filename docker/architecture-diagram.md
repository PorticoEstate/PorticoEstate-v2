# Architecture Diagram

Kartet viser Docker Compose med den anbefalte HTTPS-overstyringen i
`local-https/README.md`, der port 8088 ikke publiseres. Dette forutsetter at
overstyringen er lagt inn og `slim` er gjenopprettet. Valgfrie tjenester kjører
bare når den aktuelle profilen er aktivert.

## Application Architecture

<!-- mermaid-checked: no \n, no em-dash/en-dash, no {} in labels, subgraphs are id["label"], arrows are -->|"label"|, all subgraphs closed by end, ids unique -->
```mermaid
flowchart TD
    Browser1["Nettleser"]
    subgraph Network1["Docker-nettverk - portico_internal"]
        Caddy1["local-https - Caddy"]
        Slim1["slim - Apache og PHP"]
        Next1["nextjs - bookingfrontend"]
        Ws1["websocket - NestJS og Socket.IO"]
        Redis1[("redis")]
        Pg1[("postgres - valgfri")]
    end
    Db1[("Konfigurert database")]
    Browser1 -->|"HTTPS 443"| Caddy1
    Caddy1 -->|"HTTP 80"| Slim1
    Slim1 -->|"/bookingfrontend/client - port 3000"| Next1
    Slim1 -->|"/wss - port 8080"| Ws1
    Next1 -->|"serverkall til API"| Slim1
    Slim1 -->|"cache og meldinger"| Redis1
    Ws1 -->|"pub sub og låser"| Redis1
    Slim1 -->|"SQL"| Db1
    Ws1 -->|"SQL"| Db1
    Pg1 -.->|"alternativ hvis konfigurert"| Db1
```

### Technology Stack Summary

| Lag | Teknologi | Versjon | Formål |
|---|---|---|---|
| Lokal proxy | Caddy | 2 | HTTPS, prefiks og videresending |
| Web og API | Apache, PHP-FPM, Slim | PHP 8.5, Slim 4 | PorticoEstate og API |
| Bookingfrontend | Next.js, React, Node.js | 14.2.35, 18, 22 | Bookinggrensesnitt |
| Sanntid | NestJS, Socket.IO, Node.js | 11, 4, 22 | Sanntid og bookinghendelser |
| Cache og meldinger | Redis | alpine-image | Cache, låser og pub/sub |
| Valgfri database | PostgreSQL | 18.6 | Lokal database med profilen `db` |

### Data Storage & External Services

Applikasjonen bruker en konfigurert database; Compose starter ikke automatisk
den valgfrie PostgreSQL-tjenesten eller kobler applikasjonen til den. Redis
brukes til blant annet cache og sanntidsmeldinger. Eksterne tjenester som
autentisering og e-post avhenger av installasjonens konfigurasjon.

### Key Architectural Decisions

- Apache i `slim` videresender frontend og WebSocket-trafikk internt.
- Den anbefalte overstyringen fjerner publisering av port 8088. Uten den er
  porten fortsatt tilgjengelig direkte og kan omgå Caddy.
- `redis_data`, `postgres_data` og `local_https_data` er Docker-volumer;
  kildekode, avhengigheter og logger er også montert inn i aktuelle tjenester.

## Component Relationships

<!-- mermaid-checked: no \n, no em-dash/en-dash, no {} in labels, subgraphs are id["label"], arrows are -->|"label"|, all subgraphs closed by end, ids unique -->
```mermaid
flowchart LR
    subgraph Presentation2["Presentasjon"]
        cBrowser2["Nettleser"]
        cNext2["Next.js og React"]
    end
    subgraph Application2["Applikasjon"]
        cProxy2["Caddy"]
        cApache2["Apache"]
        cPhp2["PHP og Slim"]
        cWs2["NestJS og Socket.IO"]
    end
    subgraph Data2["Data og infrastruktur"]
        cRedis2[("Redis")]
        cDb2[("Konfigurert database")]
    end
    cBrowser2 -->|"HTTPS"| cProxy2
    cProxy2 -->|"HTTP"| cApache2
    cApache2 -->|"PHP"| cPhp2
    cApache2 -->|"frontend"| cNext2
    cApache2 -->|"WebSocket"| cWs2
    cNext2 -->|"API"| cApache2
    cPhp2 -->|"cache og hendelser"| cRedis2
    cWs2 -->|"pub sub og låser"| cRedis2
    cPhp2 -->|"SQL"| cDb2
    cWs2 -->|"SQL"| cDb2
```

### Component Inventory

| Komponent | Lag | Type | Ansvar |
|---|---|---|---|
| Caddy | Applikasjon | Proxy | HTTPS og offentlig prefiks |
| Apache | Applikasjon | Webserver | Distribuerer forespørsler til PHP, Next.js og WebSocket |
| PHP og Slim | Applikasjon | Web og API | Forretningslogikk, sider og API |
| Next.js | Presentasjon | Frontend | Bookinggrensesnitt og serverkall til API |
| NestJS og Socket.IO | Applikasjon | Sanntidstjeneste | WebSocket, varsler og booking |
| Redis | Infrastruktur | Cache og meldinger | Cache, låser og pub/sub |
| Database | Data | SQL-database | Persistente applikasjonsdata |
