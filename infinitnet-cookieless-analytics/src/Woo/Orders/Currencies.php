<?php
/**
 * Currency codes the engine stores.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * The ISO 4217 list embedded in the engine (`src/data/currencies.json`, engine 1.4.0). The engine never falls back
 * for a code it does not list: it drops the value. An order in such a currency is not sent; the status panel
 * shows the reason.
 */
final class Currencies {

	/** Listed codes, from the engine's list. */
	public const CODES = 'AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG XOF XPF YER ZAR ZMW ZWG';

	/**
	 * Whether the engine lists a code.
	 *
	 * @param string $code Currency code.
	 * @return bool
	 */
	public static function listed( string $code ): bool {
		return 1 === preg_match( '/^[A-Z]{3}$/D', $code ) && str_contains( ' ' . self::CODES . ' ', ' ' . $code . ' ' );
	}
}
