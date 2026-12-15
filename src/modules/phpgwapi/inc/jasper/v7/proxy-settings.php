<?php

$url = getenv('https_proxy') ?: getenv('HTTPS_PROXY') ?: getenv('http_proxy') ?: getenv('HTTP_PROXY');
if (!str_contains($url, '://'))
{
	$url = 'http://' . $url;
}
$proxy = parse_url($url);
if ($proxy === false || ($proxy['scheme'] ?? '') !== 'http' || empty($proxy['host'])
	|| (isset($proxy['path']) && $proxy['path'] !== '/')
	|| isset($proxy['query']) || isset($proxy['fragment']))
{
	fwrite(STDERR, "Invalid or unsupported proxy URL for Maven; configure JASPER_MAVEN_SETTINGS instead.\n");
	exit(1);
}

$excluded = [];
foreach (explode(',', getenv('no_proxy') ?: getenv('NO_PROXY') ?: '') as $host)
{
	$host = trim($host);
	if ($host === '')
	{
		continue;
	}
	if (!preg_match('/^(?:\*|\*?\.[a-zA-Z0-9._-]+|[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*)$/D', $host))
	{
		fwrite(STDERR, "Unsupported no_proxy entry for Maven; configure JASPER_MAVEN_SETTINGS instead.\n");
		exit(1);
	}
	if ($host[0] === '.')
	{
		$excluded[] = substr($host, 1);
		$host = '*' . $host;
	}
	$excluded[] = $host;
}

$xml = new XMLWriter();
$xml->openMemory();
$xml->startDocument('1.0', 'UTF-8');
$xml->startElement('settings');
$xml->startElement('proxies');
$xml->startElement('proxy');
$xml->writeElement('id', 'environment');
$xml->writeElement('active', 'true');
$xml->writeElement('protocol', 'http');
$xml->writeElement('host', $proxy['host']);
$xml->writeElement('port', (string) ($proxy['port'] ?? 80));
if (isset($proxy['user']))
{
	$xml->writeElement('username', rawurldecode($proxy['user']));
}
if (isset($proxy['pass']))
{
	$xml->writeElement('password', rawurldecode($proxy['pass']));
}
if ($excluded)
{
	$xml->writeElement('nonProxyHosts', implode('|', $excluded));
}
$xml->endElement();
$xml->endElement();
$xml->endElement();
$xml->endDocument();
echo $xml->outputMemory();
