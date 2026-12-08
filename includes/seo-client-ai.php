<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }
if (!class_exists('Runevel_Client_AI_Quote',false)) { require_once dirname(__DIR__).'/license/client-ai-quote.php'; }

/** Community displays local historical records; it neither reads credentials nor contacts an AI service. */
final class Runevel_Client_AI
{
    public static function operator_ui(): bool { return false; }
    public static function locale(): string { return Runevel_Copy::locale(); }
    public static function currency(): string { return Runevel_Client_AI_Quote::currency(self::locale()); }
    public static function version(): int { return 0; }
    public static function connection_form(): array { return array('version'=>0,'tenant'=>'','endpoint'=>''); }
    public static function account(): array|WP_Error { return Runevel_Drafts_Read::error('account','seo.client_ai.not_connected',403); }
    public static function money(array $value,string $currency): void
    {
        if (count($value)!==2 || array_diff(array_keys($value),array('currency','amount_minor')) || ($value['currency']??null)!==$currency
            || !is_string($value['amount_minor']??null) || preg_match('/^(?:0|[1-9][0-9]{0,17})$/D',$value['amount_minor'])!==1) {
            throw new RuntimeException('client_ai_money');
        }
    }
    public static function format_money(array $value): string
    {
        self::money($value,self::currency());$minor=str_pad($value['amount_minor'],3,'0',STR_PAD_LEFT);
        return substr($minor,0,-2).($value['currency']==='RUB'?',':'.').substr($minor,-2).($value['currency']==='RUB'?' ₽':' USD');
    }
}
