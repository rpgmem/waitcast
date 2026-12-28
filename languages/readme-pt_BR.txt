=== WaitCast ===

Sinalização digital para qualquer sala, corredor ou elevador, nas telas que você já tem. Acrescente senhas de atendimento quando uma recepção precisar.

== Description ==

O WaitCast transforma qualquer TV ou monitor com navegador numa tela que você controla pelo WordPress: uma sala de espera, um corredor, um elevador, um refeitório, um saguão. Pareie a tela com um código de 8 caracteres, escolha o que ela passa e quando, e ela continua passando mesmo quando a conexão cai. Quando uma recepção também precisa chamar pessoas, as mesmas telas chamam senhas de atendimento.

= O que um painel passa =

* **Imagens**: até 15 MB, como foram enviadas. Cada painel baixa a versão que cabe na sua tela. Mostradas inteiras ou preenchendo a tela, com título e texto opcionais por cima, numa faixa ou num degradê.
* **Vídeos**:
  * formato: MP4 (H.264), até 50 MB, 4 minutos e 1920 px;
  * texto: um título e um texto sobre o vídeo, nos primeiros segundos, no vídeo inteiro ou num cartão de abertura;
  * legendas: de `.srt` ou `.vtt`, encontradas pelo nome do arquivo;
  * vídeo vertical: um vídeo gravado em pé no celular preenche a tela com uma cópia desfocada de si mesmo;
  * som: passa sem som por baixo da música, ou com o próprio som.
* **Música**: MP3 ou M4A, até 20 MB, numa lista própria.
  * as faixas se emendam em fade, e o volume é nivelado em −18 LUFS, para nenhuma faixa se destacar;
  * o nome, o artista e o álbum podem aparecer na tela.
* **PDFs**: até 20 páginas, cada uma gerada como imagem ao ser adicionada e passada em sequência com um "2 / 4" no canto, sem conexão como uma imagem. Precisa do Imagick com Ghostscript no servidor.
* **Páginas da web**: mostradas ao vivo. Quando um site recusa ser mostrado dentro de outro, o painel usa o player que o site oferece (um vídeo do YouTube, por exemplo) ou um cartão com a imagem da página e um QR code. Uma página do seu próprio site sempre aparece.
* **Posts**: os últimos posts das categorias escolhidas, ou um post ou página, como um cartão com a imagem destacada e um QR code para ler no celular.
* **Cartões seus**:
  * um cartão de link com QR code (uma pesquisa, um formulário, o Wi-Fi);
  * só texto;
  * uma contagem regressiva até uma data.
* **Uma faixa de manchetes** com os últimos posts, ao longo da parte de baixo.
* **Uma agenda** dos próximos eventos, com o Free Form Certificate.
* **Em volta do conteúdo**: o relógio, o tempo no local e o seu logotipo.

= Quando cada item passa =

* **Programação**: cada item pode ser limitado a algumas datas, dias da semana, um horário do dia ou alguns painéis.
* **Horário de funcionamento**: um item pode passar só durante o horário de funcionamento, só antes de abrir, só depois de fechar ou só enquanto há pessoas esperando.
* **Tempo e ordem**: cada item fica de 1 segundo a 1 hora na tela, e as listas são ordenadas com setas.
* **Vários locais**: o conteúdo pode ser copiado para outros locais.

= Mensagens e emergências =

* **Uma mensagem** ocupa a área do conteúdo por 5 a 60 minutos: um anúncio passageiro.
* **Um aviso de emergência**:
  * ocupa a tela inteira de um painel, de um local ou de todos os locais;
  * aparece na cor do seu nível da Defesa Civil (de verde a roxo), com um toque próprio;
  * a partir do laranja, o painel também o lê em voz alta.

= Feito para telas que ninguém vigia =

* **Sem conexão**: a mídia fica guardada no aparelho, então uma queda de conexão não para o painel. Ele segue o relógio do site, não o do aparelho.
* **Cuidado com a tela**: o layout se desloca devagar, para nada marcar a tela. Fora do horário de funcionamento a tela escurece, com um relógio discreto, e acende uma hora antes de abrir.
* **Monitoramento**:
  * Aparelhos mostra quais painéis estão sem conexão, com pouco espaço ou com falha num arquivo;
  * com o Site PWA, os gestores recebem um aviso no celular quando um painel para de responder;
  * um cartão de diagnóstico pode ser mostrado em qualquer painel.
* **Formato**: horizontal ou vertical. Quatro layouts, um deles só de conteúdo.

= O que ele não faz =

* **Não tem editor de layout.** Você escolhe um de quatro layouts; não desenha zonas.
* **Não liga nem desliga a TV.** Use o timer da própria TV ou uma tomada inteligente; o WaitCast escurece a tela fora do horário de funcionamento.
* **Não passa canais de TV.** Uma transmissão ao vivo só passa pelo player incorporável de um site que permita, e só com conexão.
* **Não converte vídeos.** Um vídeo em outro formato é recusado ao ser adicionado; converta-o antes para MP4 (H.264).
* **Páginas da web ao vivo precisam de conexão.** Sem ela, o painel as pula e continua passando o cartão delas.
* **O som precisa de um toque depois que a tela reinicia**, porque os navegadores bloqueiam o som até alguém tocar na página. Uma configuração do Chrome pode liberá-lo antes.
* **Painéis mostram; não são tocados.** A interação acontece no celular, pelos QR codes.
* **iPhone e iPad como painéis**: a página não consegue ajustar o volume; ajuste-o no aparelho.
* **É preciso HTTPS.**

= Senhas de atendimento, quando você precisar =

As mesmas telas podem chamar pessoas.

* **Emissor**: um tablet ou totem emite a senha, geral ou prioritária, com um QR code para acompanhá-la no celular.
* **Painel**: chama a senha em voz alta, com um sinal sonoro, entre o conteúdo.
* **Controle**: o operador chama a próxima senha pelo navegador.
* **Extras opcionais**:
  * estimativas de espera;
  * senhas de agendamentos;
  * senhas impressas;
  * relatórios diários;
  * controle de acesso na entrada.

O nome de uma senha é criptografado e apagado após 30 dias.

= Funciona com, nunca exige =

* **Site PWA**: tela cheia, tela sempre ligada, a voz e os avisos no celular.
* **Free Form Certificate**: a agenda de eventos, as senhas de agendamentos e o controle de acesso.
* **A API REST**: permite que outro sistema gerencie o conteúdo e os painéis.

WaitCast → Documentação, a última entrada do seu menu, começa pelos passos de configuração, cada um marcado como feito ou a fazer conforme o site está, e explica cada tela.

== Installation ==

1. Baixe o `waitcast-X.Y.Z.zip` da última release no GitHub.
2. No WordPress, vá em Plugins → Adicionar novo → Enviar plugin, escolha o zip e ative.
3. Vá em WaitCast → Chave de criptografia e copie a linha `WAITCAST_ENCRYPTION_KEY` sugerida para o `wp-config.php`. Até lá, os nomes são criptografados com o salt `secure_auth` do WordPress, o que funciona, mas torna ilegíveis os nomes dos últimos 30 dias se os salts forem trocados. Adotar a chave depois não perde nada, e o cartão dessa tela traz os passos para trocá-la.
4. Coloque `[waitcast_console]` numa página para os operadores e dê a cada um o papel "WaitCast - Operator". Lá eles escolhem o guichê no início do turno, e a sessão passa a durar até 23:59, mesmo com o logout forçado do All-In-One Security ligado.

== Screenshots ==

1. Um painel só de conteúdo num saguão, passando um vídeo com título e legendas, com a faixa de manchetes, o tempo, o relógio e o logotipo.
2. Um painel vertical num elevador: uma imagem em pé com o título sobre um degradê.
3. Um aviso de emergência no nível vermelho, na tela inteira.
4. Senhas de atendimento: um painel chama uma senha ao lado do conteúdo que passa, com a senha anterior e as próximas.
5. O primeiro passo do Emissor: atendimento geral, cada nível de prioridade ou o QR code de um agendamento.
6. O controle do operador num guichê, atendendo uma senha.
7. O conteúdo que os painéis de um local passam, em ordem, com os painéis a que cada item se limita.
8. As regras de um item: segundos na tela, datas, horários, quando passa e com que frequência.
9. Aparelhos: cada painel e emissor pareado, seu estado, seu espaço e o que precisa de atenção.
10. Relatórios: números diários de um período, com exportação em CSV.

== Changelog ==

Veja o `CHANGELOG.md` no repositório do plugin.

== Upgrade Notice ==

= 1.12.0 =
Os relatórios mostram a mediana e o p90 da espera, uma senha encaminhada pode levar um motivo, um local pode ser copiado por arquivo e a página de acompanhamento pode notificar quem espera. Um dispositivo muda de local pelas configurações, e um emissor escolhe suas filas. Detalhes no CHANGELOG.md.
