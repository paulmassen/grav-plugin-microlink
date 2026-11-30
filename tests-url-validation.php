<?php

declare(strict_types=1);

namespace Grav\Common {
    class Plugin {}
}
namespace Grav\Common\Processors\Events {
    class RequestHandlerEvent {}
}
namespace Grav\Framework\Psr7 {
    class Response {
        public function __construct(int $status, array $headers, string $body) {}
    }
}
namespace RocketTheme\Toolbox\ResourceLocator {
    class UniformResourceLocator {}
}
namespace {
    require __DIR__ . '/microlink.php';

    $plugin = (new \ReflectionClass(\Grav\Plugin\MicrolinkPlugin::class))->newInstanceWithoutConstructor();
    $validator = new \ReflectionMethod(\Grav\Plugin\MicrolinkPlugin::class, 'isPublicHttpUrl');
    $validator->setAccessible(true);

    $tests = [
        ['https://93.184.216.34/article', true],
        ['http://127.0.0.1/', false],
        ['http://10.0.0.1/', false],
        ['http://169.254.169.254/latest/meta-data/', false],
        ['http://[::1]/', false],
        ['http://localhost/', false],
        ['file:///etc/passwd', false],
    ];

    foreach ($tests as [$url, $expected]) {
        if ($validator->invoke($plugin, $url) !== $expected) {
            fwrite(STDERR, "Unexpected validation result for {$url}\n");
            exit(1);
        }
    }

    echo "Microlink URL validation tests passed\n";
}
