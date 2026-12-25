<?php

namespace BernhardWebstudio\Mailer\Bridge\MsftGraphMailer\Tests\Transport;

use BernhardWebstudio\Mailer\Bridge\MsftGraphMailer\Transport\MsftGraphTransport;
use BernhardWebstudio\Mailer\Bridge\MsftGraphMailer\Transport\MsftGraphTransportFactory;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Microsoft\Graph\GraphRequestAdapter;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Abstractions\Authentication\AnonymousAuthenticationProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends mails through the real Microsoft Graph SDK; only the HTTP handler is replaced.
 */
final class MsftGraphTransportTest extends TestCase
{
	/**
	 * @var array<array{request: RequestInterface}>
	 */
	private array $history = [];

	public function testSendsMailToGraph(): void
	{
		$email = $this->createEmail()
			->cc('cc@example.com')
			->bcc('bcc@example.com')
			->replyTo('reply@example.com')
			->html('<p>Hello</p>')
			->attach("binary\0content", 'file.bin', 'application/octet-stream');

		$this->createTransport(new Response(202))->send($email);

		$this->assertCount(1, $this->history);
		$request = $this->history[0]['request'];
		$this->assertSame('POST', $request->getMethod());
		$this->assertSame('graph.microsoft.com', $request->getUri()->getHost());
		$this->assertSame('/v1.0/users/sender@example.com/sendMail', rawurldecode($request->getUri()->getPath()));
		$this->assertStringStartsWith('application/json', $request->getHeaderLine('Content-Type'));

		$payload = $this->getPayload();
		$this->assertTrue($payload['savetosentitems']);

		$message = $payload['message'];
		$this->assertSame('Test subject', $message['subject']);
		$this->assertSame('html', $message['body']['contentType']);
		$this->assertSame('<p>Hello</p>', $message['body']['content']);
		$this->assertSame(
			[
				'address' => 'to@example.com',
				'name' => 'Recipient',
			],
			$message['toRecipients'][0]['emailAddress']
		);
		$this->assertSame('cc@example.com', $message['ccRecipients'][0]['emailAddress']['address']);
		$this->assertSame('bcc@example.com', $message['bccRecipients'][0]['emailAddress']['address']);
		$this->assertSame('reply@example.com', $message['replyTo'][0]['emailAddress']['address']);

		$this->assertTrue($message['hasAttachments']);
		$this->assertCount(1, $message['attachments']);
		$attachment = $message['attachments'][0];
		$this->assertSame('#microsoft.graph.fileAttachment', $attachment['@odata.type']);
		$this->assertSame('file.bin', $attachment['name']);
		$this->assertSame('application/octet-stream', $attachment['contentType']);
		$this->assertSame("binary\0content", base64_decode($attachment['contentBytes'], true));
	}

	public function testSendsPlainTextWithoutSavingToSentItems(): void
	{
		$this->createTransport(new Response(202), '&saveToSent=0')->send($this->createEmail()->text('Hello'));

		$payload = $this->getPayload();
		$this->assertFalse($payload['savetosentitems']);
		$this->assertSame('text', $payload['message']['body']['contentType']);
		$this->assertSame('Hello', $payload['message']['body']['content']);
		$this->assertFalse($payload['message']['hasAttachments']);
	}

	public function testGraphErrorsBecomeTransportExceptions(): void
	{
		$transport = $this->createTransport(new Response(
			403,
			[
				'Content-Type' => 'application/json',
			],
			'{"error":{"code":"ErrorAccessDenied","message":"Access is denied."}}'
		));

		$this->expectException(TransportException::class);
		$this->expectExceptionMessage('MSFT Graph API error: Access is denied.');
		$transport->send($this->createEmail()->text('Hello'));
	}

	public function testClientIsCreatedFromDsn(): void
	{
		$client = (new \ReflectionMethod(MsftGraphTransport::class, 'getClient'))->invoke($this->createFromDsn());

		$this->assertInstanceOf(GraphServiceClient::class, $client);
		$this->assertSame('https://graph.microsoft.com/v1.0', $client->getRequestAdapter()->getBaseUrl());
	}

	/**
	 * Graph treats the parameters of an action case-insensitively, and the SDK's casing varies
	 */
	private function getPayload(): array
	{
		$body = (string) $this->history[0]['request']->getBody();

		return array_change_key_case(json_decode($body, true, 512, JSON_THROW_ON_ERROR));
	}

	private function createEmail(): Email
	{
		return (new Email())
			->from('sender@example.com')
			->to(new Address('to@example.com', 'Recipient'))
			->subject('Test subject');
	}

	private function createFromDsn(string $options = ''): MsftGraphTransport
	{
		$dsn = Dsn::fromString('msft+graph://client-id:client-secret@outlook.com?tenant=tenant-id' . $options);
		$transport = (new MsftGraphTransportFactory(new EventDispatcher(), null, new NullLogger()))->create($dsn);
		$this->assertInstanceOf(MsftGraphTransport::class, $transport);

		return $transport;
	}

	private function createTransport(Response $response, string $options = ''): MsftGraphTransport
	{
		$stack = HandlerStack::create(new MockHandler([$response]));
		$stack->push(Middleware::history($this->history));
		$adapter = new GraphRequestAdapter(
			new AnonymousAuthenticationProvider(),
			new Client([
				'handler' => $stack,
				'http_errors' => false,
			])
		);

		$transport = $this->createFromDsn($options);
		(new \ReflectionProperty(MsftGraphTransport::class, 'client'))->setValue(
			$transport,
			GraphServiceClient::createWithRequestAdapter($adapter)
		);

		return $transport;
	}
}
