<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreSign contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use donatj\MockWebServer\MockWebServer;
use donatj\MockWebServer\Response as MockWebServerResponse;
use GuzzleHttp\Psr7\Response;
use Libresign\NextcloudBehat\NextcloudApiContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class NextcloudWebDavTest extends TestCase {
	private const XML = <<<'XML'
		<d:multistatus xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns" xmlns:oc="http://owncloud.org/ns">
		  <d:response><d:propstat><d:prop>
		    <nc:fileid>123</nc:fileid>
		    <d:getetag>etag</d:getetag>
		    <oc:permissions>RW</oc:permissions>
		  </d:prop></d:propstat></d:response>
		</d:multistatus>
		XML;

	public static function supportedProperties(): iterable {
		yield 'Nextcloud default namespace' => ['fileid', '123'];
		yield 'explicit Nextcloud namespace' => ['nc:fileid', '123'];
		yield 'DAV namespace' => ['d:getetag', 'etag'];
		yield 'ownCloud namespace' => ['oc:permissions', 'RW'];
	}

	#[DataProvider('supportedProperties')]
	public function testReadWebDavProperty(string $property, string $expected): void {
		$context = new WebDavTestContext();
		$context->setTestResponse(new Response(207, [], self::XML));
		$context->theWebDavResponseShouldContainPropertyWithValue($property, $expected);
		$context->fetchWebDavPropertyTo($property, 'RESULT');
		self::assertSame($expected, $context->getField('RESULT'));
	}

	public function testMissingPropertyFails(): void {
		$context = new WebDavTestContext();
		$context->setTestResponse(new Response(207, [], self::XML));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('not found');
		$context->fetchWebDavPropertyTo('nc:does-not-exist', 'RESULT');
	}

	public function testXmlPropertyCannotInjectXPath(): void {
		$context = new WebDavTestContext();
		$context->setTestResponse(new Response(207, [], self::XML));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid WebDAV property name');
		$context->fetchWebDavPropertyTo('fileid[1]', 'RESULT');
	}

	public function testMalformedXmlFailsClearly(): void {
		$context = new WebDavTestContext();
		$context->setTestResponse(new Response(207, [], '<d:multistatus'));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid XML');
		$context->fetchWebDavPropertyTo('fileid', 'RESULT');
	}

	public function testUnexpectedWebDavStatusFails(): void {
		$context = new WebDavTestContext();
		$context->setTestResponse(new Response(404, [], self::XML));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('207');
		$context->fetchWebDavPropertyTo('fileid', 'RESULT');
	}

	public function testWebDavPathTraversalIsRejected(): void {
		$context = new WebDavTestContext();
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('traversal');
		$context->sendWebDavRequest('test', 'GET', 'Documents/../secret.pdf');
	}

	public function testUnsupportedWebDavMethodIsRejected(): void {
		$context = new WebDavTestContext();
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Unsupported');
		$context->sendWebDavRequest('test', 'POST', 'secret.pdf');
	}

	#[DataProvider('successfulUploadStatuses')]
	public function testUploadSendsTheFileUnchanged(int $status): void {
		$server = $this->startServerAnswering($status);
		$context = new WebDavTestContext();
		$context->useServer($server->getServerRoot());
		$context->setField('FILE_ID', '123');

		$context->userUploadsFileTo('test', 'fixtures/placeholder.txt', 'Documents/<FILE_ID>.txt');

		$request = $server->getLastRequest();
		self::assertNotNull($request);
		self::assertSame('PUT', $request->getRequestMethod());
		self::assertSame('/remote.php/dav/files/test/Documents/123.txt', $request->getRequestUri());
		self::assertStringEqualsFile(__DIR__ . '/fixtures/placeholder.txt', $request->getInput());
	}

	public static function successfulUploadStatuses(): iterable {
		yield 'new file' => [201];
		yield 'overwritten file' => [204];
	}

	public function testUploadRefusedByTheServerFails(): void {
		$context = new WebDavTestContext();
		$context->useServer($this->startServerAnswering(403)->getServerRoot());
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('403');
		$context->userUploadsFileTo('test', 'fixtures/placeholder.txt', 'placeholder.txt');
	}

	public function testUploadOfMissingFileFails(): void {
		$context = new WebDavTestContext();
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('does-not-exist.pdf');
		$context->userUploadsFileTo('test', 'fixtures/does-not-exist.pdf', 'document.pdf');
	}

	private function startServerAnswering(int $status): MockWebServer {
		$server = new MockWebServer();
		$server->start();
		$server->setDefaultResponse(new MockWebServerResponse('', [], $status));
		return $server;
	}
}

final class WebDavTestContext extends NextcloudApiContext {
	public function setTestResponse(ResponseInterface $response): void {
		$this->response = $response;
	}

	public function useServer(string $baseUrl): void {
		$this->baseUrl = $baseUrl;
	}

	public function setField(string $key, string $value): void {
		$this->fields[$key] = $value;
	}

	/**
	 * This repository isn't a Nextcloud app, so it has no appinfo dir.
	 */
	#[\Override]
	public static function findParentDirContainingFile(string $filename): string {
		return __DIR__;
	}

	public function getField(string $key): ?string {
		return $this->fields[$key] ?? null;
	}
}
