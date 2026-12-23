<?php
/**
 * Card 10634790678: a reply read from the mailbox is posted as the member wrote it - letters decoded, no quoted mail.
 *
 * The structures are what imap_fetchstructure() returns for these mails: type 0 text, 1 multipart, 2 a forwarded mail,
 * 5 image; encoding 3 base64, 4 quoted-printable.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro\Extensions;

use WP_UnitTestCase;

class ReplyByEmailMailTextTest extends WP_UnitTestCase {

	private const EXT = 'Jetonomy_Pro\\Extensions\\Reply_By_Email\\Extension';

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( self::EXT ) ) {
			$this->markTestSkipped( 'Jetonomy Pro reply-by-email extension not loaded.' );
		}
	}

	private static function part( int $type, string $subtype, int $encoding = 0, string $charset = 'UTF-8', array $extra = array() ): object {
		return (object) array_merge(
			array(
				'type'       => $type,
				'subtype'    => $subtype,
				'encoding'   => $encoding,
				'parameters' => array(
					(object) array(
						'attribute' => 'CHARSET',
						'value'     => $charset,
					),
				),
			),
			$extra
		);
	}

	private static function multipart( string $subtype, object ...$parts ): object {
		return (object) array(
			'type'    => 1,
			'subtype' => $subtype,
			'parts'   => $parts,
		);
	}

	/** @return array<string, array{0: object, 1: array<string, string>, 2: string}> */
	public static function mails(): array {
		$plain = self::part( 0, 'PLAIN', 4 );
		$html  = self::part( 0, 'HTML', 4 );
		$file  = self::part( 0, 'PLAIN', 0, 'UTF-8', array( 'disposition' => 'attachment' ) );
		return array(
			'Gmail, accents'                     => array( self::multipart( 'ALTERNATIVE', $plain, $html ), array( '1' => 'Caf=C3=A9 au lait', '2' => '<p>no</p>' ), 'Café au lait' ),
			'one plain part'                     => array( self::part( 0, 'PLAIN', 4 ), array( '1' => 'Caf=C3=A9' ), 'Café' ),
			'base64'                             => array( self::multipart( 'ALTERNATIVE', self::part( 0, 'PLAIN', 3 ) ), array( '1' => base64_encode( 'Grüße' ) ), 'Grüße' ),
			'only HTML, with a quote'            => array( self::part( 0, 'HTML', 4 ), array( '1' => '<div>Tr=C3=A8s bien</div><blockquote>Old mail</blockquote>' ), 'Très bien' ),
			'an attachment beside the text'      => array( self::multipart( 'MIXED', self::multipart( 'ALTERNATIVE', $plain, $html ), self::part( 5, 'JPEG', 3 ) ), array( '1.1' => 'See =C3=A0 photo', '1.2' => 'no', '2' => 'no' ), 'See à photo' ),
			'a text file is not the reply'       => array( self::multipart( 'MIXED', $file, $html ), array( '1' => 'file contents', '2' => '<p>Reply</p>' ), 'Reply' ),
			'a forwarded mail is not the reply'  => array( self::multipart( 'MIXED', (object) array( 'type' => 2, 'subtype' => 'RFC822', 'parts' => array( $plain ) ), $plain ), array( '1.1' => 'forwarded', '2' => 'Mine' ), 'Mine' ),
			'old character set'                  => array( self::part( 0, 'PLAIN', 4, 'ISO-8859-1' ), array( '1' => 'Caf=E9' ), 'Café' ),
			'a character set PHP does not know'  => array( self::part( 0, 'PLAIN', 4, 'x-unknown' ), array( '1' => 'Caf=E9' ), 'Café' ),
			'an empty plain part, HTML has text' => array( self::multipart( 'ALTERNATIVE', $plain, $html ), array( '1' => " \r\n", '2' => '<p>Here</p>' ), 'Here' ),
			'photo first, then text'             => array( self::multipart( 'MIXED', $plain, self::part( 5, 'JPEG', 3 ), $plain ), array( '1' => "\r\n", '2' => 'no', '3' => 'Text after photo' ), 'Text after photo' ),
			'a photo in the middle'              => array( self::multipart( 'MIXED', $plain, self::part( 5, 'JPEG', 3 ), $plain ), array( '1' => 'Before', '2' => 'no', '3' => 'After' ), "Before\n\nAfter" ),
			'a photo in the middle of HTML'      => array( self::multipart( 'ALTERNATIVE', $plain, self::multipart( 'MIXED', $html, self::part( 5, 'JPEG', 3 ), $html ) ), array( '1' => '', '2.1' => '<p>Before</p>', '2.2' => 'no', '2.3' => '<p>After</p>' ), "Before\n\nAfter" ),
			'a text file shown in the mail'      => array( self::multipart( 'MIXED', $plain, self::part( 0, 'PLAIN', 0, 'UTF-8', array( 'disposition' => 'inline', 'dparameters' => array( (object) array( 'attribute' => 'FILENAME', 'value' => 'log.txt' ) ) ) ) ), array( '1' => 'Mine', '2' => 'file contents' ), 'Mine' ),
			'Gmail, only HTML'                   => array( self::part( 0, 'HTML', 4 ), array( '1' => '<div dir=3D"ltr">Merci</div><br><div class=3D"gmail_quote"><div class=3D"gmail_attr">On Tue, Jan 5, 2027 at 10:30 AM Forum &lt;<a>a@b.test</a>&gt; wrote:<br></div><blockquote>Old <blockquote>older</blockquote></blockquote></div>' ), 'Merci' ),
			'Thunderbird, only HTML'             => array( self::part( 0, 'HTML', 4 ), array( '1' => '<body><p>Merci</p><div class=3D"moz-cite-prefix">On 1/5/2027 10:30 AM, Forum wrote:<br></div><blockquote type=3D"cite">Old</blockquote></body>' ), 'Merci' ),
			'HTML answers between quotes'        => array( self::part( 0, 'HTML', 4 ), array( '1' => '<blockquote>One?</blockquote><div>Yes</div><blockquote>Two?</blockquote><div>No</div>' ), "Yes\n\n\nNo" ),
			'no text at all'                     => array( self::multipart( 'MIXED', self::part( 5, 'JPEG', 3 ) ), array( '1' => 'xx' ), '' ),
		);
	}

	/**
	 * @dataProvider mails
	 *
	 * @param object                $structure Mail structure.
	 * @param array<string, string> $bodies    Raw body per part number.
	 * @param string                $expected  Text.
	 */
	public function test_the_text_of_a_mail( object $structure, array $bodies, string $expected ): void {
		$fetch = static fn( string $part ): string => $bodies[ $part ] ?? 'WRONG PART ' . $part;
		$this->assertSame( $expected, trim( ( new \ReflectionMethod( self::EXT, 'mail_text' ) )->invoke( null, $structure, $fetch ) ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function intros(): array {
		$q = "\n\n> Old line\n>\n> Another\n";
		return array(
			'Gmail'                             => array( "Thanks\n\nOn Tue, Jan 5, 2027 at 10:30 AM Community\n<hello@example.com> wrote:" . $q, 'Thanks' ),
			'another language'                  => array( "Danke\n\nAm Di., 5. Jan. 2027 um 10:30 Uhr schrieb Ann:" . $q, 'Danke' ),
			'Thunderbird, German'               => array( "Danke\n\nAm 05.01.27 um 10:30 schrieb QA Forum:" . $q, 'Danke' ),
			'Thunderbird, US'                   => array( "Thanks\n\nOn 1/5/27 10:30 AM, QA Forum wrote:" . $q, 'Thanks' ),
			'Thunderbird, long year'            => array( "Thanks\n\nOn 1/5/2027 10:30 AM, QA Forum wrote:" . $q, 'Thanks' ),
			'year first'                        => array( "Thanks\n\nOn 27-01-05 10:30, QA Forum wrote:" . $q, 'Thanks' ),
			'own time before a quote stays'     => array( 'Meet at 10:30:' . $q, 'Meet at 10:30:' ),
			'own date before a quote stays'     => array( 'The plan of 05.01.27:' . $q, 'The plan of 05.01.27:' ),
			'own words right above the line'    => array( "Thanks\nOn Tue, Jan 5, 2027 at 10:30 AM Ann wrote:\n> Old", 'Thanks' ),
			'own words before a quote stay'     => array( "Here are 3 options:" . $q, 'Here are 3 options:' ),
			'own words after the quote'         => array( "On Tue, Jan 5, 2027 at 10:30 AM Ann wrote:\n> Old line\n\nMy answer", "> Old line\n\nMy answer" ),
			'below the quote, short date'       => array( "On 1/5/27 10:30 AM, QA wrote:\n> Hello\n\nMy answer", "> Hello\n\nMy answer" ),
			'below the quote, long date'        => array( "\nOn 1/5/2027 10:30 AM, QA wrote:\n\n> Hello\nMy answer", "> Hello\nMy answer" ),
			'below the quote, wrapped line'     => array( "On Tue, Jan 5, 2027 at 10:30 AM Ann\n<ann@example.com> wrote:\n> Hello\n\nMy answer", "> Hello\n\nMy answer" ),
			'answers between quotes'            => array( "On Tue, Jan 5, 2027 at 10:30 AM Ann wrote:\n> One\nYes\n> Two\nThe call on 6 Jan 2027 at 9:15:\n> Three\nNo", "> One\nYes\n> Two\nThe call on 6 Jan 2027 at 9:15:\n> Three\nNo" ),
			'own first line above a quote'      => array( "Meet at 10:30:\n> Hello\n\nMy answer", "Meet at 10:30:\n> Hello\n\nMy answer" ),
			'greeting above the line'           => array( "Hi Ann,\nOn Tue, Jan 5, 2027 at 10:30 AM Ann wrote:\n> Hello\n\nMy answer", "Hi Ann,\nOn Tue, Jan 5, 2027 at 10:30 AM Ann wrote:\n> Hello\n\nMy answer" ),
			'nothing quoted'                    => array( "The meeting on 5 Jan 2027 at 10:30:", 'The meeting on 5 Jan 2027 at 10:30:' ),
			'empty'                             => array( '', '' ),
		);
	}

	/** @dataProvider intros */
	public function test_the_line_above_the_quote_goes( string $body, string $expected ): void {
		$out = ( new \ReflectionMethod( self::EXT, 'drop_quote_intro' ) )->invoke( null, $body );
		$out = trim( (string) preg_replace( '/\n+(>[^\n]*\n*)+$/', '', $out ) );
		$this->assertSame( $expected, $out );
	}
}
