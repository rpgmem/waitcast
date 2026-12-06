=== WaitCast ===
Contributors: rpgmem
Tags: fila, senhas, sinalização digital, totem, recepção
Requires at least: 6.8
Tested up to: 7.1.5
Stable tag: 0.1.0
Requires PHP: 8.3
License: AGPLv3 or later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

Senhas de atendimento e sinalização digital: um totem emite a senha, um painel a chama entre as mídias programadas e um controle do operador chama a próxima.

== Description ==

O WaitCast cuida da fila e das telas de uma recepção a partir do WordPress. Um totem pareado emite as senhas, um painel pareado as chama com a voz do próprio aparelho enquanto passa imagens, vídeos e páginas programados, e um operador conectado chama a próxima senha num controle colocado por shortcode. Um painel também pode passar só conteúdo, onde não há atendimento.

O plugin está em desenvolvimento e ainda não tem versão publicada. WaitCast → Documentação, a última entrada do seu menu, começa pelos passos de configuração, cada um marcado como feito ou a fazer conforme o site está, e explica cada tela.

== Installation ==

1. Baixe o `waitcast-X.Y.Z.zip` da última release no GitHub.
2. No WordPress, vá em Plugins → Adicionar novo → Enviar plugin, escolha o zip e ative.
3. Vá em WaitCast → Chave de criptografia e copie a linha `WAITCAST_ENCRYPTION_KEY` sugerida para o `wp-config.php`. Até lá, os nomes são criptografados com o salt `secure_auth` do WordPress, o que funciona, mas torna ilegíveis os nomes dos últimos 30 dias se os salts forem trocados. Adotar a chave depois não perde nada, e o cartão dessa tela traz os passos para trocá-la.
4. Coloque `[waitcast_console]` numa página para os operadores e dê a cada um o papel "WaitCast - Operator". Lá eles escolhem o guichê no início do turno, e a sessão passa a durar até 23:59, mesmo com o logout forçado do All-In-One Security ligado.

== Changelog ==

Veja o `CHANGELOG.md` no repositório do plugin.

== Upgrade Notice ==

= 0.1.0 =
Em desenvolvimento: o plugin se instala e se atualiza pelo GitHub, e ainda não faz mais nada. Veja o CHANGELOG.md.
