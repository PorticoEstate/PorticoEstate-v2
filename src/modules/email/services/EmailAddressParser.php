<?php

namespace App\modules\email\services;

use PHPMailer\PHPMailer\PHPMailer;
use ZBateson\MailMimeParser\Header\AddressHeader;

final class EmailAddressParser
{
	public static function parse(string $value): array
	{
		$addresses = [];
		foreach ((new AddressHeader('To', $value))->getAddresses() as $address)
		{
			$email = $address->getEmail();
			if (PHPMailer::validateAddress($email))
			{
				$addresses[] = ['address' => $email, 'name' => $address->getName() ?? ''];
			}
		}
		return $addresses;
	}
}
