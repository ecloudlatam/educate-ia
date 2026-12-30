import os

import boto3
from botocore.exceptions import BotoCoreError, ClientError

from .application import MissingRole, ProviderUnavailable


def aws_client(service: str):
    return boto3.client(service, region_name=os.getenv("AWS_DEFAULT_REGION", "us-east-1"))


class AwsIdentity:
    def session(self) -> dict:
        role = os.environ.get("AWS_LIVENESS_ROLE_ARN")
        if not role:
            raise MissingRole("Configura el rol de Face Liveness")
        try:
            credentials = aws_client("sts").assume_role(
                RoleArn=role, RoleSessionName="educa-liveness", DurationSeconds=900,
            )["Credentials"]
            session_id = aws_client("rekognition").create_face_liveness_session()["SessionId"]
        except (BotoCoreError, ClientError) as exc:
            raise ProviderUnavailable("Face Liveness no está disponible") from exc
        return {
            "sessionId": session_id,
            "region": os.getenv("AWS_DEFAULT_REGION", "us-east-1"),
            "credentials": {
                "accessKeyId": credentials["AccessKeyId"],
                "secretAccessKey": credentials["SecretAccessKey"],
                "sessionToken": credentials["SessionToken"],
                "expiration": credentials["Expiration"].isoformat(),
            },
        }


    def liveness(self, session_id: str) -> dict:
        try:
            return aws_client("rekognition").get_face_liveness_session_results(SessionId=session_id)
        except (BotoCoreError, ClientError) as exc:
            raise ProviderUnavailable("Rekognition no pudo verificar la identidad") from exc

    def matches(self, reference: bytes, picture: bytes, threshold: int) -> bool:
        try:
            matches = aws_client("rekognition").compare_faces(
                SourceImage={"Bytes": reference}, TargetImage={"Bytes": picture},
                SimilarityThreshold=threshold,
            )["FaceMatches"]
            return bool(matches)
        except (BotoCoreError, ClientError) as exc:
            raise ProviderUnavailable("Rekognition no pudo verificar la identidad") from exc
