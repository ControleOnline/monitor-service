## Ponto de entrada

- Documentação funcional: [`README.md`](README.md) e a épica ControleOnline/app-community#1848.
- Regras transversais de qualidade e fluxo de branches: `https://github.com/ControleOnline/agents-mcp`.
- Aplicação Symfony 8.2: cada componente é configurado na própria chave raiz (`cache:`, `lock:`...);
  `config/reference.php` lista as opções. Prefira atributos (`#[Route]`, `#[Autowire]`...) a YAML.
- Hospedagem compartilhada: nada de workers, processos longos ou cron frequente; tudo cabe em `/monitor/run`.
- HTTP de saída em PHP: sempre `GuzzleHttp\Client`, nunca `curl_*`.
- Segredos só em `.env.local` do servidor ou secrets do GitHub; nunca em código, issue, PR ou log
  (não logue mensagens de exceção de driver: podem conter DSN).
- Comentários de código em inglês, perto da regra.
