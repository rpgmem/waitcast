=== WaitCast ===

Senhas de atendimento e sinalização digital: um totem emite a senha, um painel a chama entre as mídias programadas e um controle do operador chama a próxima.

== Description ==

O WaitCast cuida da fila e das telas de uma recepção a partir do WordPress, nos tablets e TVs que a recepção já tem. Os aparelhos são pareados com um código de 8 caracteres e não precisam de conta.

* **Emissor:** um tablet ou totem onde a pessoa escolhe atendimento geral ou um nível de prioridade (80 anos ou mais, os demais grupos prioritários) e o serviço, digita o nome e tira uma senha com um QR code para acompanhá-la no celular. O QR code de um agendamento preenche os dados.
* **Painel:** uma TV, na horizontal ou na vertical, que chama as senhas em um de quatro layouts, com a voz do próprio aparelho e um sinal sonoro. Entre as chamadas, passa imagens, vídeos com título e legendas, música, páginas da web, links, posts, texto, números, contagens regressivas, uma faixa de manchetes e uma agenda dos eventos do Free Form Certificate conforme a programação, guardados no aparelho para que uma queda de conexão não o pare. Um painel também pode passar só conteúdo.
* **Controle:** uma página onde um operador conectado assume um guichê pelo turno e chama, chama de novo, finaliza, marca ausente, devolve à fila, reclassifica ou encaminha uma senha e, onde o local permite, fecha o dia antes da hora. Com o Site PWA, também é uma tela do aplicativo.
* **Estimativas:** o emissor e a página de acompanhamento mostram quantas pessoas estão à frente e uma espera aproximada, pelos tempos de atendimento do dia.
* **Relatórios:** números diários por local e serviço, com exportação em CSV. O nome de uma senha é criptografado e apagado após 30 dias; os relatórios nunca guardam nomes.
* **Controle de acesso:** um emissor, ou um operador no Controle, registra quem entra: o nome, o CPF ou RF, o e-mail e uma foto, conforme cada emissor pede. Os registros são criptografados, guardados de 90 a 366 dias e lidos mascarados só pelo papel Auditor, e um visitante recorrente é encontrado pelo CPF ou RF. Requer o Free Form Certificate, que guarda a auditoria.

O Site PWA, quando ativo, dá aos aparelhos tela cheia, tela sempre ligada, a voz e avisos: para a pessoa conectada quando sua senha está perto, é chamada ou volta à fila e para os gestores quando um aparelho para de responder. O Free Form Certificate pode alimentá-lo com senhas dos seus agendamentos. Nenhum dos dois é obrigatório.

Outro sistema pode gerenciar o conteúdo e os painéis pela API REST, entrando com uma senha de aplicativo de uma conta só dele, com o papel WaitCast - Integration. O WaitCast guarda todos os registros e aplica todas as regras; o outro sistema só lê e envia comandos.

WaitCast → Documentação, a última entrada do seu menu, começa pelos passos de configuração, cada um marcado como feito ou a fazer conforme o site está, e explica cada tela.

== Installation ==

1. Baixe o `waitcast-X.Y.Z.zip` da última release no GitHub.
2. No WordPress, vá em Plugins → Adicionar novo → Enviar plugin, escolha o zip e ative.
3. Vá em WaitCast → Chave de criptografia e copie a linha `WAITCAST_ENCRYPTION_KEY` sugerida para o `wp-config.php`. Até lá, os nomes são criptografados com o salt `secure_auth` do WordPress, o que funciona, mas torna ilegíveis os nomes dos últimos 30 dias se os salts forem trocados. Adotar a chave depois não perde nada, e o cartão dessa tela traz os passos para trocá-la.
4. Coloque `[waitcast_console]` numa página para os operadores e dê a cada um o papel "WaitCast - Operator". Lá eles escolhem o guichê no início do turno, e a sessão passa a durar até 23:59, mesmo com o logout forçado do All-In-One Security ligado.

== Screenshots ==

1. Um painel no layout A: o conteúdo à esquerda e, à direita, a chamada, a senha anterior e as próximas.
2. O primeiro passo do Emissor: atendimento geral, cada nível de prioridade ou o QR code de um agendamento.
3. O controle do operador num guichê, atendendo uma senha.
4. A visão geral da administração: os números de hoje por local e o que precisa de atenção.
5. O conteúdo que os painéis de um local passam, em ordem, com as regras de cada item.
6. Relatórios: números diários de um período, com exportação em CSV.

== Changelog ==

Veja o `CHANGELOG.md` no repositório do plugin.

== Upgrade Notice ==

= 1.7.0 =
Novos conteúdos nos painéis: só texto, faixa de manchetes e agenda dos eventos do Free Form Certificate (requer o FFC 7.6.0). Cards com texto sobre a imagem; vídeos com título e legendas. Agendamento sem comparecimento é informado à origem. Detalhes no CHANGELOG.md.
