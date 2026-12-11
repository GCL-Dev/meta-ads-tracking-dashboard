# Meta Ads Tracking & Automation Dashboard (White-Label)

Painel operacional white-label em **PHP + JSON** para monitoramento de campanhas da **Meta Marketing API (v19.0)**, consolidação de **webhooks de conversão em tempo real** e controle direto de orçamento, status e regras automatizadas — sem dependência de banco de dados SQL pesado.

---

## Principais Funcionalidades

- **Sincronização Meta Ads API (`sync.php`):** puxa métricas da conta de anúncios, estrutura de campanhas/conjuntos/anúncios, gastos, impressões, cliques e atribuição por Pixel.
- **Receptor de Webhooks (`webhook.php`):** registra eventos de checkout/pagamento (`Pago` / `Pendente`) com `flock` seguro contra concorrência e suporte a múltiplos subdomínios/ofertas.
- **Gestão Direta de Campanhas (`toggle_campaign.php`, `update_budget.php`):** pausa/ativa campanhas e ajusta `daily_budget` diretamente pela interface protegida por sessão e CSRF token.
- **Motor de Regras & Multi-Dashboard (`save_rules.php`, `create_dashboard.php`):** criação de instâncias white-label por subdomínio e persistência de regras operacionais em JSON.
- **Camada de Segurança (`index.php`):** autenticação por sessão, proteção CSRF e rate-limiting por IP.

---

## Estrutura do Projeto

| Arquivo | Responsabilidade |
|---|---|
| `index.php` | Interface do painel, autenticação e controle CSRF |
| `sync.php` | Integração paginada com Graph API (`v19.0`) |
| `webhook.php` | Ingestão de webhooks de checkout/vendas |
| `toggle_campaign.php` | Ativação/pausa de campanhas via API |
| `update_budget.php` | Atualização de orçamento diário (`daily_budget`) |
| `save_rules.php` | Persistência de regras automatizadas |
| `create_dashboard.php` | Provisionamento de painéis multi-tenant por subdomínio |
| `dashboard_data.example.json` | Modelo de payload JSON para referência |

---

## Configuração Rápida (White-Label)

1. Copie `.env.example` para `.env` e defina as variáveis de ambiente no seu servidor (`DASHBOARD_USER`, `DASHBOARD_PASS`, `META_ACCESS_TOKEN`, `META_AD_ACCOUNT_ID`).
2. Copie `dashboard_data.example.json` para `dashboard_data.json` para inicializar o armazenamento local.
3. Configure os webhooks da sua plataforma de checkout apontando para `https://seu-dominio/webhook.php`.

> **Nota de Portfólio:** Esta é a versão white-label pública do sistema desenvolvido para operação real de tráfego direto. Todas as credenciais, tokens e dados reais de campanha foram removidos e substituídos por variáveis de ambiente.

---

**Autor:** [Gabriel César Lopes](https://www.linkedin.com/in/gabriel-cesar-lopes/) · [gabriel.criaaqui.com](https://gabriel.criaaqui.com/)
