<?php declare(strict_types=1);

namespace BlockPlus\Form;

use Common\Form\Element as CommonElement;
use Laminas\Form\Element;
use Laminas\Form\Fieldset;

/**
 * Fieldset of the block that displays the last messages of social networks.
 */
class SocialFieldset extends Fieldset
{
    public function init(): void
    {
        $this
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][accounts]',
                'type' => CommonElement\ArrayTextarea::class,
                'options' => [
                    'label' => 'Accounts', // @translate
                    'info' => 'One account by line. The network is detected from the format: "@name@server" or the url of the account for the Fediverse (Mastodon, etc.), a handle like "name.bsky.social" or the url for Bluesky, a simple name for Twitter, fetched from a mirror site set in the main settings. The network can be set as prefix: "bluesky:", "fediverse:" or "x:". The messages of all accounts are sorted by date.', // @translate
                ],
                'attributes' => [
                    'id' => 'social-accounts',
                    'required' => true,
                    'rows' => 3,
                    'placeholder' => <<<'TXT'
                        psl-univ.bsky.social
                        @name@mastodon.social
                        psl_univ
                        TXT,
                ],
            ])
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][limit]',
                'type' => Element\Number::class,
                'options' => [
                    'label' => 'Number of messages', // @translate
                ],
                'attributes' => [
                    'id' => 'social-limit',
                    'min' => '0',
                ],
            ])
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][reposts]',
                'type' => Element\Checkbox::class,
                'options' => [
                    'label' => 'Display reposts', // @translate
                ],
                'attributes' => [
                    'id' => 'social-reposts',
                ],
            ])
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][replies]',
                'type' => Element\Checkbox::class,
                'options' => [
                    'label' => 'Display replies', // @translate
                ],
                'attributes' => [
                    'id' => 'social-replies',
                ],
            ])
            ->add([
                'name' => 'o:block[__blockIndex__][o:data][privacy]',
                'type' => CommonElement\Note::class,
                'options' => [
                    'text' => 'Privacy: the images of the messages are loaded by the browsers of the visitors from the servers of the network, that receive their ip address. So this block is not compliant with the GDPR without the consent of the visitors.', // @translate
                ],
                'attributes' => [
                    'id' => 'social-privacy',
                ],
            ])
        ;
    }
}
