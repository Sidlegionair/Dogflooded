<?php

declare(strict_types=1);

namespace Dog;

/** Local bilingual vocabulary. Keep distinct terms per identifier or query. */
final class TaskTerms
{
    private const STOP = 'the for with and that how from this what where into explain change find update fix add '
        . 'code class function method public protected private static final return void int string bool array '
        . 'waar welk welke waarom wat hoe voor van het een aan met deze naar wordt worden moet zijn bij '
        . 'uit als die dit dat door over binnen vind zoek toon geef pas wijzig leg werkt staat hier kan niet '
        . 'methode functie klasse willen wil kunnen onze wanneer tijdens onder gebruikt ';

    // First word is the canonical identifier. Unmapped words retain their spelling.
    private const GROUPS = [
        'payroll loon lonen verloning salaris salarissen salarisadministratie loonadministratie loonrun salarisrun',
        'calculate calculates calculated calculation calculations calculating bereken berekent '
            . 'berekend berekenen berekening berekeningen',
        'gross bruto brutobedrag',
        'net netto nettobedrag',
        'rate rates tarief tarieven uurloon uurtarief uurprijs loontarief',
        'hour hours hourly uur uren werktijd werkuren',
        'minute minutes minuut minuten',
        'employee employees medewerker medewerkers werknemer werknemers personeelslid',
        'employer employers werkgever werkgevers',
        'contract contracts overeenkomst overeenkomsten contracten',
        'reimbursement reimburse reimbursements expenses expense vergoeding vergoedingen '
            . 'vergoeden vergoed onkosten declaratie declaraties',
        'claim claims aanvraag aanvragen geclaimd',
        'receipt receipts bon bonnen bonnetje kassabon bonbedrag bewijsstuk',
        'approved approve approval approves goedkeuren goedgekeurd goedkeuring akkoord toegestaan',
        'limit limits cap capped maximum maximale maximaal max grens bovengrens limiet plafond '
            . 'maximumbedrag begrensd gemaximeerd',
        'amount amounts bedrag bedragen',
        'customer customers client klant klanten opdrachtgever',
        'account accounts rekening rekeningen',
        'override overrides afwijkende special exception exceptions uitzondering uitzonderingen '
            . 'afwijking afwijkend aangepaste afgesproken',
        'standard default standaard normaal reguliere normaalgesproken',
        'policy policies beleid regeling regelingen beleidsregel beleidsregels',
        'effective ingangsdatum ingaan geldig geldigvanaf peildatum ingangsdata',
        'date datum datums',
        'close closes rondt closing afsluiten afsluiting sluit afgesloten afsluit',
        'statement statements payslip payslips loonstrook loonstroken salarisstrook loonfiche overzicht overzichten',
        'publish published publiceren gepubliceerd publiceer publiceert',
        'send sends verzenden versturen verstuurd verzendt verstuurt stuur verzonden',
        'handle handles verwerken verwerkt verwerk afhandelen afhandeling afhandelt',
        'external extern externe buitenlands',
        'local lokaal lokale interne',
        'source sources bron bronnen',
        'register registration registreer registreert registratie registreren geregistreerd',
        'bind binding bindings koppeling koppelt gekoppeld gebonden',
        'dispatch dispatched dispatches inplannen',
        'event events gebeurtenis gebeurtenissen',
        'listener listeners luisteraar luistert',
        'job jobs taak taken achtergrondtaak',
        'queue queued queues wachtrij',
        'validation validate validates validatie valideren valideert controleer controleert',
        'request verzoek verzoeken',
        'rules rule regel validatieregels',
        'invoice invoices factuur facturen facturatie',
        'payment payments pay betaling betalingen uitbetalen uitbetaling betalen',
        'order orders bestelling bestellingen',
        'leave verlof vakantie verlofdagen',
        'sick ziekte ziek ziekmelding',
        'balance saldo',
        'total totaal totaalbedrag',
        'permission permissions rechten toestemming bevoegdheid',
        'user users gebruiker gebruikers',
        'configuration config configuratie instellingen',
        'database databank',
        'create creates aanmaken maken maakt',
        'delete deletes verwijderen verwijderd verwijder',
        'save saves slaat bewaren opslaan opgeslagen',
        'search zoeken',
        'export exporteren',
        'import importeren',
        'hr personeelszaken personeelsysteem personeelssysteem personeelsadministratie',
        'controller endpoint eindpunt',
        'period periode perioden periodes',
        'processing verwerking verwerkingen',
        'negative negatief negatieve',
        'reject rejected afgewezen afwijzen',
        'pilot proef',
        'round rounded rounding afronden afgerond afronding',
        'cent cents centen',
        'requester aanvrager',
        'finish voltooien voltooid',
        'paid betaald uitbetaald',
        'orderline bestelregel',
        'financial financieel financiele',
        'status toestand',
        'report rapportage rapport',
        'vat btw',
        'tax belasting belastingen',
        'discount korting kortingen',
        'absence verzuim afwezigheid',
        'bank bankrekening',
        'schedule planning plannen gepland',
        'custom klantspecifiek klantspecifieke',
        'overtime overwerk overuren',
    ];

    /** @var array<string,string> */
    private static array $dictionary = [];

    /** @return list<string> */
    public static function words(string $text): array
    {
        if (!self::$dictionary) {
            foreach (self::GROUPS as $group) {
                $words = explode(' ', $group);
                foreach ($words as $word) {
                    self::$dictionary[$word] ??= $words[0];
                }
            }
        }
        $text = preg_replace('/(?<=[\p{Ll}\d])(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u', ' ', $text) ?? '';
        $text = strtr(mb_strtolower($text, 'UTF-8'), [
            'ë' => 'e', 'é' => 'e', 'è' => 'e', 'ï' => 'i', 'ü' => 'u', 'ó' => 'o', 'ö' => 'o', 'á' => 'a',
        ]);
        preg_match_all('/\p{L}[\p{L}\d]*/u', $text, $matches);
        $terms = [];
        foreach ($matches[0] as $word) {
            if (strlen($word) > 128) {
                continue;
            }
            if ((strlen($word) < 3 && $word !== 'hr') || str_contains(' ' . self::STOP . ' ', " $word ")) {
                continue;
            }
            foreach ((self::concepts($word) ?: [$word]) as $concept) {
                $terms[$concept] = true;
            }
        }
        return array_keys($terms);
    }

    /** @return list<string> */
    private static function concepts(string $word): array
    {
        if (isset(self::$dictionary[$word])) {
            return [self::$dictionary[$word]];
        }
        // Split only complete compounds, allowing a Dutch linking s.
        for ($i = min(22, strlen($word) - 3); $i >= 3; --$i) {
            $left = self::$dictionary[substr($word, 0, $i)] ?? null;
            if ($left !== null) {
                $right = substr($word, $i);
                $end = self::$dictionary[$right] ?? null;
                if ($end === null && str_starts_with($right, 's')) {
                    $end = self::$dictionary[substr($right, 1)] ?? null;
                }
                if ($end !== null) {
                    return [$left, $end];
                }
            }
        }
        return [];
    }

    /**
     * @param list<array{type:string,target:string,source?:string}> $edges
     * @return array<string,int>
     */
    public static function weights(string $id, string $kind, string $signature, string $path, array $edges): array
    {
        $parts = explode('\\', $id);
        $name = explode('::', (string) array_pop($parts));
        $member = array_pop($name);
        $primary = self::words($member);
        $weight = in_array($kind, ['method','function'], true) ? 14 : 9;
        $terms = array_fill_keys($primary, $weight);
        $terms += array_fill_keys(self::words(implode(' ', $name)), 8);
        $terms += array_fill_keys(self::words(implode(' ', $parts)), 5);
        foreach (array_slice($edges, 0, 32) as $edge) {
            $role = match ($edge['type']) {
                'dispatch' => 'queue dispatch job',
                'throws' => in_array($edge['target'], ['InvalidArgumentException','DomainException'], true)
                    ? 'reject validation' : '',
                'bind', 'contextual_bind' => 'bind container ' . ($edge['source'] ?? ''),
                'listen' => 'event listener',
                'route' => 'route controller',
                'relationship' => 'relation model',
                'event' => 'event',
                'validation_rule' => 'validation rule',
                default => '',
            };
            if ($role !== '') {
                $terms += array_fill_keys(self::words(Repository::redact($role)), 6);
            }
            if ($edge['type'] === 'calls') {
                $terms += array_fill_keys(self::words(Repository::redact($edge['target'])), 2);
            }
        }
        $terms += array_fill_keys(self::words($path), 2);
        $terms += array_fill_keys(self::words($signature), 1);
        return array_slice($terms, 0, 64, true);
    }
}
