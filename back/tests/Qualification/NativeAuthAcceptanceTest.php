<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Tests\Qualification;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Identity\PrincipalStatus;
use SymSvel\Module\Auth\Token\AccessTokenLookup;
use SymSvel\Module\Auth\Token\AccessTokenRecord;
use SymSvel\Module\Auth\Token\AccessTokenVerifier;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Contents\Acceptance\AcceptanceSubject;
use SymSvel\Module\Contents\Acceptance\AuthAcceptanceSubject;

final class NativeAuthAcceptanceTest extends TestCase
{
    public function testNativeAuthResolverRejectsWrongScopeExpiredRevokedAndInactivePrincipals(): void
    {
        $root = getenv('SYMSVEL_CONTENTS_NATIVE_AUTH');
        self::assertIsString($root);
        foreach (['Token/TokenSubject','Token/AccessTokenRecord','Token/AccessTokenLookup','Token/AccessTokenVerifier',
            'Identity/PrincipalStatus','Identity/RequestPrincipalResolver','Identity/AuthenticatedTokenResolver'] as $path) {
            require_once $root.'/back/src/'.$path.'.php';
        }

        $token = str_repeat('a',43);
        $subject = new TokenSubject('app',42);
        $expiry = new \DateTimeImmutable('+1 hour');
        $lookup = new class(hash('sha256',$token), new AccessTokenRecord($subject,$expiry,null)) implements AccessTokenLookup {
            public function __construct(private string $hash, public AccessTokenRecord $record) {}
            public function findAccessByHash(string $hash): ?AccessTokenRecord {
                return hash_equals($this->hash,$hash) ? $this->record : null;
            }
        };
        $status = new class implements PrincipalStatus {
            public bool $active = true;
            public function isActive(TokenSubject $subject): bool { return $this->active; }
        };
        $adapter = new AuthAcceptanceSubject(new AuthenticatedTokenResolver(new AccessTokenVerifier($lookup),$status));
        $request = Request::create('/?subject_id=99','GET',[],[],[],['HTTP_AUTHORIZATION'=>'Bearer '.$token]);
        self::assertSame((new AcceptanceSubject('app','42'))->key,$adapter->resolve($request)?->key);
        self::assertNull($adapter->resolve(Request::create('/?subject_id=42')));
        self::assertNull($adapter->resolve(Request::create('/','GET',[],[],[],['HTTP_AUTHORIZATION'=>'Bearer '.str_repeat('b',43)])));
        $lookup->record = new AccessTokenRecord(new TokenSubject('bo',42),$expiry,null);
        self::assertNull($adapter->resolve($request));
        $lookup->record = new AccessTokenRecord($subject,new \DateTimeImmutable('-1 hour'),null);
        self::assertNull($adapter->resolve($request));
        $lookup->record = new AccessTokenRecord($subject,$expiry,new \DateTimeImmutable());
        self::assertNull($adapter->resolve($request));
        $lookup->record = new AccessTokenRecord($subject,$expiry,null);
        $status->active = false;
        self::assertNull($adapter->resolve($request));
        self::assertNull((new AuthAcceptanceSubject(null))->resolve($request));
    }
}
