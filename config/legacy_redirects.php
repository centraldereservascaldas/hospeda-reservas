<?php

return [
    'canonical_origin' => 'https://centraldereservascaldas.com',
    'hosts' => [
        'centraldereservascaldas.com',
        'www.centraldereservascaldas.com',
        'centraldereservascaldas.com.br',
        'www.centraldereservascaldas.com.br',
    ],
    'legacy_domains' => [
        'centraldereservascaldas.com.br',
        'www.centraldereservascaldas.com.br',
    ],
    // Enable only after verifying the old operational routes on the Stays tenant.
    'operational_origin' => env('LEGACY_STAYS_PUBLIC_ORIGIN'),
    'paths' => [
        'mapas-lacqua-diroma' => '/?destination=diroma',
        'lagoa-quente-flat-service' => '/?destination=lagoa%20quente',
    ],
    'condominiums' => [
        'thermasplace' => '6a3560da78b17e1b6cffee9b',
        'thermas-place' => '6a3560da78b17e1b6cffee9b',
        'thermasboulevard' => '6a32b9ee834bbbf9de8a860d',
        'goldendolphinsupreme' => '6a4e914dcdba15f2fe23abfe',
        'aquariusflat' => '6a32a879024c3c27b14a7c05',
        'golden-dolphin-grand-hotel' => '6a343986e8b091c491d6591d',
        'diromaresorts' => '6a735481250ea6a4196062dc',
        'thermasdascaldas' => '6a3557c3ed75d16e024fcc4d',
        'thermasdascaldas-1' => '6a3557c3ed75d16e024fcc4d',
        'ecologicville' => '6a32ce8bbf733c817978821d',
        'edorado-park' => '6a32ef0309f3d524370f8bf3',
        'recantodobosque' => '6a34b6c3aec9e9b4b11b48d9',
        'evian' => '6a33eb67e8a3f777605767b5',
        'vitoria' => '6a7341cd6f8b60a63ae2331b',
        'diroma-internalcional-resorts' => '6a735481250ea6a4196062dc',
        'lagoa-quente-hotel' => '6a3493f0aec9e9b4b1190ca4',
    ],
];
