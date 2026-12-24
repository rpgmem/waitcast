<?php
/**
 * No comment or i18n source string is written in Portuguese.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every versioned artifact is in English (`CLAUDE.md`); this is the part of
 * that rule a test can read. A comment line, or an i18n source string, fails
 * when it carries TWO DISTINCT Portuguese function words: one word collides
 * with English and code, two essentially never co-occur in an English
 * technical sentence. A quoted or backticked span is mentioned, not used, so
 * it is stripped before matching. Ported from Free Form Certificate (#1260).
 *
 * It does not see a single Portuguese word, `languages/` (the translation),
 * `CHANGELOG.md`, commit messages or PR bodies.
 */
class CommentLanguageTest extends TestCase {

	/**
	 * Portuguese words, accented and unaccented. Deliberately wide: the
	 * two-word rule and the quote rule are what make that safe.
	 *
	 * @var array<int, string>
	 */
	private const WORDS = array(
		// Determiners, pronouns and prepositions -- the densest signal in any sentence.
		'aos', 'ao', 'às', 'à', 'cada', 'cuja', 'cujo', 'das', 'dos', 'ela', 'elas', 'ele', 'eles',
		'esta', 'este', 'essa', 'esse', 'isso', 'isto', 'lhe', 'nas', 'nem', 'nenhum', 'nenhuma', 'num',
		'numa', 'para', 'pela', 'pelas', 'pelo', 'pelos', 'qualquer', 'quais', 'que', 'quem', 'seu',
		'seus', 'sua', 'suas', 'todo', 'toda', 'todos', 'todas', 'uma', 'com', 'sem', 'sobre', 'entre',
		'dentro', 'fora',

		// Conjunctions and adverbs.
		'ainda', 'antes', 'apenas', 'aqui', 'abaixo', 'acima', 'assim', 'até', 'ate', 'depois',
		'enquanto', 'então', 'entao', 'mais', 'menos', 'mesmo', 'muito', 'nunca', 'onde', 'ou', 'pois',
		'porém', 'porem', 'porque', 'quando', 'sempre', 'só', 'somente', 'também', 'tambem', 'já', 'ja',

		// Verb forms that carry a technical sentence.
		'cai', 'chama', 'declara', 'deve', 'devem', 'devolve', 'edita', 'entra', 'estão', 'estao',
		'existe', 'existem', 'faz', 'fazem', 'fica', 'grava', 'guarda', 'mora', 'monta', 'nasce',
		'passou', 'passaram', 'pode', 'podem', 'precisa', 'puxa', 'responde', 'retorna', 'roda', 'sai',
		'segue', 'será', 'sera', 'têm', 'foi', 'são', 'sao', 'vem', 'vêm', 'vê', 'viraria', 'é',

		// Nouns and adjectives the codebase's own prose uses.
		'aba', 'antiga', 'antigo', 'arquivo', 'aviso', 'banco', 'bruto', 'campo', 'campos', 'chave',
		'coluna', 'consulta', 'contagem', 'convite', 'cor', 'correcao', 'defeito', 'degrau', 'envelope',
		'envio', 'escrita', 'esquema', 'falha', 'ficheiro', 'função', 'funcao', 'gravação', 'gravacao',
		'janela', 'laço', 'laco', 'leitura', 'linha', 'linhas', 'lote', 'metodo', 'modulo', 'motivo',
		'numero', 'obrigatorio', 'opcional', 'prazo', 'prefixo', 'primeiro', 'propria', 'proprio',
		'própria', 'razão', 'razao', 'repositorio', 'requisicao', 'asercao', 'segundo', 'senha',
		'tabela', 'tamanho', 'tela', 'ultima', 'último', 'usuário', 'usuario', 'valor', 'variavel',
		'variáveis', 'varredura', 'vazia', 'vazio', 'versão', 'versao', 'nao', 'não',

		// The vocabulary of a stylesheet comment (#1827). Every one of these sat
		// in a Portuguese CSS comment the list above could not see, because the
		// sheets talk about corners, borders and widths rather than tables and
		// keys -- `Controles: sem contorno, um botão deixa de parecer clicável.`
		// shipped in four sheets carrying a single word from it.
		'botão', 'botao', 'botões', 'botoes', 'contorno', 'controles', 'deixa', 'parecer', 'clicável',
		'clicavel', 'largura', 'pega', 'pegam', 'azul', 'borda', 'bordas', 'sombra', 'negrito', 'margem',
		'fundo', 'escuro', 'temas', 'dois', 'definição', 'definicao', 'quebra', 'texto', 'dados',
		'responsivo', 'telas', 'maior', 'menores', 'pouco', 'glifo', 'ícone', 'icone', 'sucesso',
		'escala', 'branco', 'papel', 'mostra', 'usado', 'temporário', 'temporario', 'gaveta', 'movido',
		'utilitários', 'utilitarios', 'descrições', 'descricoes', 'legíveis', 'legiveis', 'correções',
		'correcoes', 'composto', 'dava', 'incluído', 'incluido', 'confortável', 'confortavel',
		'destaque', 'grossa', 'suave',

	);

	/**
	 * How many distinct words make a line Portuguese.
	 */
	private const MIN_DISTINCT = 2;

	/**
	 * Directory names never scanned, at any depth.
	 *
	 * @var array<int, string>
	 */
	private const SKIP_DIRS = array( '.git', 'node_modules', 'vendor', 'libs', 'languages', 'coverage', 'coverage-js', 'build' );

	/**
	 * The file extensions read.
	 *
	 * @var array<int, string>
	 */
	private const EXTENSIONS = array( 'php', 'js', 'mjs', 'css', 'go' );

	/**
	 * Quoted spans: backticks, single quotes, double quotes.
	 */
	private const QUOTED = '/`[^`]*`|\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/u';

	/**
	 * The i18n functions whose first argument is a source string.
	 *
	 * @var array<int, string>
	 */
	private const I18N = array( '__', '_e', '_x', '_ex', '_n', '_nx', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e', 'esc_html_x', 'esc_attr_x' );

	/**
	 * Distinct Portuguese words in a piece of text, quoted spans removed.
	 *
	 * @param string $text The text.
	 * @return array<int, string>
	 */
	private static function portuguese_words( string $text ): array {
		$pattern  = '/\b(?:' . implode( '|', self::WORDS ) . ')\b/iu';
		$unquoted = (string) preg_replace( self::QUOTED, ' ', $text );
		if ( 0 === preg_match_all( $pattern, $unquoted, $matches ) ) {
			return array();
		}
		$words = array_values( array_unique( array_map( 'mb_strtolower', $matches[0] ) ) );
		sort( $words );
		return $words;
	}

	/**
	 * The comment text on a line, tracking a block comment across lines.
	 *
	 * Quoted spans are stripped first, so a `'/*'` inside a string opens no
	 * block; only the comment span is returned, never the code beside it.
	 *
	 * @param string $line     The raw line.
	 * @param bool   $in_block Whether a block was open before it; set to the state after it.
	 */
	private static function comment_text( string $line, bool &$in_block ): string {
		$code   = (string) preg_replace( self::QUOTED, ' ', $line );
		$text   = '';
		$offset = 0;
		$length = strlen( $code );
		while ( $offset < $length ) {
			if ( $in_block ) {
				$close = strpos( $code, '*/', $offset );
				if ( false === $close ) {
					$text .= substr( $code, $offset );
					break;
				}
				$text    .= substr( $code, $offset, $close - $offset );
				$in_block = false;
				$offset   = $close + 2;
				continue;
			}
			$open         = strpos( $code, '/*', $offset );
			$line_comment = strpos( $code, '//', $offset );
			if ( false !== $line_comment && ( false === $open || $line_comment < $open ) ) {
				$text .= substr( $code, $line_comment + 2 );
				break;
			}
			if ( false === $open ) {
				break;
			}
			$in_block = true;
			$offset   = $open + 2;
		}
		return $text;
	}

	/**
	 * Whether a file name is read: a listed extension, never a minified copy.
	 *
	 * @param string $name The file name.
	 */
	private static function is_read( string $name ): bool {
		return in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true )
			&& ! str_ends_with( $name, '.min.js' ) && ! str_ends_with( $name, '.min.css' );
	}

	/**
	 * Every file read, repo-relative, by a recursive iterator.
	 *
	 * @return array<int, string>
	 */
	private static function files(): array {
		$root   = dirname( __DIR__, 2 );
		$found  = array();
		$filter = new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			static fn( \SplFileInfo $file ): bool => $file->isDir()
				? ! in_array( $file->getFilename(), self::SKIP_DIRS, true )
				: self::is_read( $file->getFilename() )
		);
		foreach ( new \RecursiveIteratorIterator( $filter ) as $file ) {
			if ( $file instanceof \SplFileInfo ) {
				$found[] = substr( $file->getPathname(), strlen( $root ) + 1 );
			}
		}
		sort( $found );
		return $found;
	}

	/**
	 * The same list, by a second traversal with `scandir()`.
	 *
	 * @param string $dir      An absolute directory.
	 * @param string $relative Its path from the root.
	 * @return array<int, string>
	 */
	private static function recount( string $dir, string $relative = '' ): array {
		$found = array();
		foreach ( (array) scandir( $dir ) as $name ) {
			$name = (string) $name;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			$rel  = '' === $relative ? $name : $relative . '/' . $name;
			if ( is_dir( $path ) ) {
				if ( ! in_array( $name, self::SKIP_DIRS, true ) ) {
					$found = array_merge( $found, self::recount( $path, $rel ) );
				}
			} elseif ( self::is_read( $name ) ) {
				$found[] = $rel;
			}
		}
		return $found;
	}

	/**
	 * Every comment line carrying two Portuguese words, in the given sources.
	 *
	 * @param array<string, string> $sources Repo-relative path => contents.
	 * @return array{hits: array<int, string>, lines: int}
	 */
	private static function scan_comments( array $sources ): array {
		$hits  = array();
		$lines = 0;
		foreach ( $sources as $relative => $source ) {
			$in_block = false;
			foreach ( explode( "\n", $source ) as $index => $line ) {
				$comment = self::comment_text( $line, $in_block );
				if ( '' === trim( $comment ) ) {
					continue;
				}
				++$lines;
				$words = self::portuguese_words( $comment );
				if ( count( $words ) >= self::MIN_DISTINCT ) {
					$hits[] = $relative . ':' . ( $index + 1 ) . ' [' . implode( ', ', $words ) . '] ' . trim( $line );
				}
			}
		}
		return array(
			'hits'  => $hits,
			'lines' => $lines,
		);
	}

	/**
	 * The first literal argument of every i18n call in a PHP source, by tokens.
	 *
	 * @param string $source PHP source.
	 * @return array<int, array{line: int, text: string}>
	 */
	private static function source_strings( string $source ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static fn( $t ): bool => ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);
		$found  = array();
		$count  = count( $tokens );
		for ( $i = 0; $i + 2 < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$previous = $tokens[ $i - 1 ] ?? null;
			if ( is_array( $previous ) && in_array( $previous[0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
				continue;
			}
			if ( ! in_array( ltrim( $token[1], '\\' ), self::I18N, true ) || '(' !== $tokens[ $i + 1 ] ) {
				continue;
			}
			$argument = $tokens[ $i + 2 ];
			if ( is_array( $argument ) && T_CONSTANT_ENCAPSED_STRING === $argument[0] ) {
				$found[] = array(
					'line' => (int) $argument[2],
					'text' => stripcslashes( substr( $argument[1], 1, -1 ) ),
				);
			}
		}
		return $found;
	}

	/**
	 * Every file read, with its contents.
	 *
	 * @return array<string, string>
	 */
	private static function sources(): array {
		$root    = dirname( __DIR__, 2 );
		$sources = array();
		foreach ( self::files() as $relative ) {
			$sources[ $relative ] = (string) file_get_contents( $root . '/' . $relative );
		}
		return $sources;
	}

	public function test_no_comment_is_written_in_portuguese(): void {
		$scan = self::scan_comments( self::sources() );
		self::assertSame(
			array(),
			$scan['hits'],
			"A comment written in Portuguese. Every versioned artifact is in English (CLAUDE.md).\n"
				. "Portuguese that is DATA the sentence operates on goes in quotes or backticks.\n"
				. implode( "\n", $scan['hits'] )
		);
	}

	public function test_no_i18n_source_string_is_written_in_portuguese(): void {
		$found = array();
		foreach ( self::sources() as $relative => $source ) {
			if ( ! str_ends_with( $relative, '.php' ) ) {
				continue;
			}
			foreach ( self::source_strings( $source ) as $string ) {
				// The literal IS the text here, so the quote rule must not run.
				$words = self::portuguese_words( str_replace( array( '`', '"', "'" ), ' ', $string['text'] ) );
				if ( count( $words ) >= self::MIN_DISTINCT ) {
					$found[] = $relative . ':' . $string['line'] . ' [' . implode( ', ', $words ) . '] ' . $string['text'];
				}
			}
		}
		self::assertSame( array(), $found, "An i18n source string in Portuguese: every .po translates FROM the source.\n" . implode( "\n", $found ) );
	}

	/**
	 * The scan reads every file a second traversal finds, this one included,
	 * and the two halves read what they claim to: an empty scan never reads
	 * as clean.
	 */
	public function test_the_scan_reaches_the_tree(): void {
		$files   = self::files();
		$recount = self::recount( dirname( __DIR__, 2 ) );
		sort( $recount );
		self::assertSame( $recount, $files, 'The two traversals disagree.' );
		self::assertContains( 'tests/Unit/CommentLanguageTest.php', $files );
		self::assertContains( 'waitcast.php', $files );

		$sources = self::sources();
		self::assertGreaterThan( 0, self::scan_comments( $sources )['lines'], 'The comment scan read no comment.' );

		$strings = 0;
		$calls   = 0;
		$names   = implode( '|', array_map( 'preg_quote', self::I18N ) );
		foreach ( $sources as $relative => $source ) {
			// This file's canary holds i18n calls inside a string, which only the regex sees.
			if ( str_ends_with( $relative, '.php' ) && 'tests/Unit/CommentLanguageTest.php' !== $relative ) {
				$strings += count( self::source_strings( $source ) );
				$calls   += (int) preg_match_all( '/(?<![\w>:$])\\\\?(?:' . $names . ')\(\s*([\'"])/', (string) php_strip_whitespace( dirname( __DIR__, 2 ) . '/' . $relative ) );
			}
		}
		self::assertGreaterThan( 0, $strings, 'The source-string scan read no string.' );
		self::assertSame( $calls, $strings, 'The token scan and a regex recount disagree on the i18n calls.' );
	}

	public function test_two_distinct_words_are_required_and_a_quoted_span_is_mentioned(): void {
		$source = implode(
			"\n",
			array(
				'<?php',
				'// Retorna o valor para a tela.',
				"// Note: the field is 'nao'.",
				'// See `para que` in the glossary.',
				'$x = 1; // retorna o campo',
				'/*',
				'   que fica vazio */',
				"\$y = '/* not a comment */'; // para",
			)
		);
		$hits   = self::scan_comments( array( 'canary.php' => $source ) )['hits'];
		self::assertCount( 3, $hits, implode( "\n", $hits ) );
		self::assertStringStartsWith( 'canary.php:2 ', $hits[0] );
		self::assertStringStartsWith( 'canary.php:5 ', $hits[1], 'a trailing comment is read' );
		self::assertStringStartsWith( 'canary.php:7 ', $hits[2], 'a block is read past its opener' );

		$strings = self::source_strings( "<?php __( 'Salvar para depois', 'x' ); \$o->__( 'no' ); esc_html_e( 'Save', 'x' );" );
		self::assertSame( array( 'Salvar para depois', 'Save' ), array_column( $strings, 'text' ) );
	}
}
